<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Services\SmsGatewayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SmsController extends Controller
{
    public function __construct(private SmsGatewayService $gateway) {}

    /** Last 9 digits of a phone number: 0655285285, 255655285285 and +255 655 285 285 all give 655285285. */
    private function phoneKey(string $phone): string
    {
        return substr(preg_replace('/\D/', '', $phone), -9);
    }

    /**
     * Numbers (as phone keys) that already received an SMS in the last $hours hours. A message whose
     * delivery is unconfirmed (gateway timeout) counts as received: it may well have gone out.
     */
    private function recentlyMessaged(array $keys, int $hours): array
    {
        if ($hours <= 0 || $keys === []) {
            return [];
        }
        $found = [];
        // array keys of all-digit strings come back as integers: compare as text, like substr() returns
        foreach (array_chunk(array_map('strval', $keys), 500) as $chunk) {
            $rows = SmsLog::query()
                ->where('created_at', '>=', now()->subHours($hours))
                ->where(function ($q) {
                    $q->whereIn('status', ['sent', 'delivered'])->orWhere('error_message', 'like', 'Unconfirmed%');
                })
                ->whereIn(DB::raw('substr(phone, -9)'), $chunk)
                ->pluck('phone');
            foreach ($rows as $phone) {
                $found[$this->phoneKey($phone)] = true;
            }
        }

        return array_keys($found);
    }

    private function sentResponse(SmsCampaign $campaign, int $removed, bool $repeat = false)
    {
        return response()->json([
            'status'             => 'sent',
            'campaign_id'        => $campaign->id,
            'shoot_id'           => $campaign->shoot_id,
            'total'              => $campaign->total_recipients,
            'skipped'            => (int) $campaign->skipped_count,
            'duplicates_removed' => $removed,
            'repeated_request'   => $repeat,
        ]);
    }

    /**
     * Send a campaign — bulk send via Kilakona (one API call for all recipients).
     *
     * Duplicate protection: numbers repeated in the request are sent once; numbers that already received
     * an SMS in the last `sms.recent_hours` hours are skipped; and a repeated request carrying the same
     * `idempotency_key` returns the campaign that already exists instead of sending again.
     */
    public function send(Request $request)
    {
        $v = Validator::make($request->all(), [
            'title'              => 'required|string|max:255',
            'message'            => 'required|string|max:918',
            'recipients'         => 'required|array|min:1|max:5000',
            'recipients.*.phone' => 'required|string',
            'recipients.*.name'  => 'nullable|string|max:100',
            'idempotency_key'    => 'nullable|string|max:80',
        ]);

        if ($v->fails()) {
            return response()->json(['status' => 'error', 'errors' => $v->errors()], 422);
        }

        $userId = $request->user()->id;
        $key    = $request->input('idempotency_key');

        if ($key && ($existing = SmsCampaign::where('idempotency_key', $key)->where('created_by', $userId)->first())) {
            return $this->sentResponse($existing, 0, true);
        }

        // 1. the same number twice in one request: once
        $unique  = [];
        $removed = 0;
        foreach ($request->recipients as $r) {
            $k = $this->phoneKey($r['phone']);
            if ($k === '' || isset($unique[$k])) {
                $removed++;
                continue;
            }
            $unique[$k] = $r;
        }

        // 2. numbers that already received an SMS recently: skipped
        $recent  = array_flip($this->recentlyMessaged(array_keys($unique), (int) config('sms.recent_hours', 24)));
        $skipped = count(array_intersect_key($unique, $recent));
        $send    = array_values(array_diff_key($unique, $recent));

        if ($send === []) {
            return response()->json([
                'status'             => 'skipped',
                'campaign_id'        => null,
                'total'              => 0,
                'skipped'            => $skipped,
                'duplicates_removed' => $removed,
            ]);
        }

        try {
            $campaign = SmsCampaign::create([
                'title'            => $request->title,
                'message'          => $request->message,
                'total_recipients' => count($send),
                'skipped_count'    => $skipped,
                'status'           => 'sending',
                'created_by'       => $userId,
                'idempotency_key'  => $key ?: null,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // two requests with the same key at the same moment: the other one won, answer with its campaign
            if ($key && ($existing = SmsCampaign::where('idempotency_key', $key)->first())) {
                return $this->sentResponse($existing, 0, true);
            }
            throw $e;
        }

        // Create per-recipient log entries
        foreach ($send as $r) {
            SmsLog::create([
                'campaign_id'    => $campaign->id,
                'recipient_name' => $r['name'] ?? null,
                'phone'          => $r['phone'],
                'status'         => 'pending',
            ]);
        }

        $phones      = array_column($send, 'phone');
        $callbackUrl = url("/api/v1/sms/delivery-callback/{$campaign->id}");

        $result = $this->gateway->sendBulk($phones, $request->message, $callbackUrl);

        if ($result['success']) {
            $shootId = $result['shoot_id'] ?? null;
            $simulated = $result['simulated'] ?? false;

            $campaign->update([
                'shoot_id'       => $shootId,
                'status'         => 'completed',
                'sent_count'     => $campaign->total_recipients,
                'delivered_count'=> $simulated ? $campaign->total_recipients : 0,
            ]);

            SmsLog::where('campaign_id', $campaign->id)
                ->update(['status' => $simulated ? 'delivered' : 'sent', 'sent_at' => now()]);

            return $this->sentResponse($campaign->refresh(), $removed);
        }

        // No answer in time: the messages may have gone out. Mark them "unconfirmed" so they still count as
        // received (they are not sent again by a retry) and tell the user not to resend.
        if (! empty($result['uncertain'])) {
            $campaign->update(['status' => 'failed', 'uncertain' => true, 'failed_count' => 0]);
            SmsLog::where('campaign_id', $campaign->id)
                ->update(['status' => 'failed', 'error_message' => 'Unconfirmed: the gateway did not answer in time, the SMS may have been sent']);

            return response()->json([
                'status'      => 'uncertain',
                'campaign_id' => $campaign->id,
                'total'       => $campaign->total_recipients,
                'message'     => 'The SMS gateway did not answer in time. The messages may already have been sent, so do NOT send again: check the History tab and the delivery report first.',
            ], 202);
        }

        // Gateway failure (clearly not sent)
        $campaign->update([
            'status'       => 'failed',
            'failed_count' => $campaign->total_recipients,
        ]);
        SmsLog::where('campaign_id', $campaign->id)
            ->update(['status' => 'failed', 'error_message' => $result['error'] ?? 'Gateway error']);

        return response()->json([
            'status'  => 'error',
            'message' => $result['error'] ?? 'SMS gateway error.',
        ], 502);
    }

    /**
     * GET /sms/duplicates[?from=YYYY-MM-DD&to=YYYY-MM-DD]
     * Everyone (of this user's campaigns) who received more than one SMS, with the campaign and date of each
     * one, plus people who received SMS on two different numbers.
     */
    public function duplicates(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to'   => ['nullable', 'date_format:Y-m-d'],
        ]);

        $logs = SmsLog::query()
            ->join('sms_campaigns', 'sms_campaigns.id', '=', 'sms_logs.campaign_id')
            ->where('sms_campaigns.created_by', $request->user()->id)
            ->where(function ($q) {
                $q->whereIn('sms_logs.status', ['sent', 'delivered'])->orWhere('sms_logs.error_message', 'like', 'Unconfirmed%');
            })
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('sms_campaigns.created_at', '>=', $d.' 00:00:00'))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('sms_campaigns.created_at', '<=', $d.' 23:59:59'))
            ->orderBy('sms_campaigns.created_at')->orderBy('sms_logs.id')
            ->get([
                'sms_logs.id', 'sms_logs.campaign_id', 'sms_logs.recipient_name', 'sms_logs.phone', 'sms_logs.status',
                'sms_logs.error_message', 'sms_logs.sent_at', 'sms_campaigns.title as campaign_title',
                'sms_campaigns.created_at as campaign_date',
            ]);

        $byPhone = [];
        $byName  = [];
        foreach ($logs as $log) {
            $send = [
                'campaign_id'    => $log->campaign_id,
                'campaign_title' => $log->campaign_title,
                // ISO 8601 with its time zone offset, so the browser shows the user's local time (not UTC)
                'campaign_date'  => \Illuminate\Support\Carbon::parse($log->campaign_date)->toIso8601String(),
                'sent_at'        => $log->sent_at ? \Illuminate\Support\Carbon::parse($log->sent_at)->toIso8601String() : null,
                'status'         => str_starts_with((string) $log->error_message, 'Unconfirmed') ? 'unconfirmed' : $log->status,
                'phone'          => $log->phone,
            ];
            $k = $this->phoneKey($log->phone);
            $byPhone[$k]['phone'] = $log->phone;
            $byPhone[$k]['name']  = $byPhone[$k]['name'] ?? ($log->recipient_name ?: null);
            $byPhone[$k]['sends'][] = $send;

            $name = trim((string) $log->recipient_name);
            if ($name !== '') {
                $byName[mb_strtolower($name)]['name'] = $name;
                $byName[mb_strtolower($name)]['numbers'][$k] = $log->phone;
                $byName[mb_strtolower($name)]['sends'][] = $send;
            }
        }

        $people = [];
        foreach ($byPhone as $row) {
            if (count($row['sends']) < 2) {
                continue;
            }
            $campaigns = array_unique(array_column($row['sends'], 'campaign_id'));
            $people[] = [
                'phone'     => $row['phone'],
                'name'      => $row['name'],
                'times'     => count($row['sends']),
                'campaigns' => count($campaigns),
                // all in one campaign = the list itself had the number twice; otherwise it was sent again later
                'type'      => count($campaigns) === 1 ? 'same_campaign' : 'across_campaigns',
                'sends'     => $row['sends'],
            ];
        }
        usort($people, fn ($a, $b) => [$b['times'], $a['name'] ?? ''] <=> [$a['times'], $b['name'] ?? '']);

        $sameName = [];
        foreach ($byName as $row) {
            if (count($row['numbers']) > 1) {
                $sameName[] = ['name' => $row['name'], 'numbers' => array_values($row['numbers']), 'times' => count($row['sends']), 'sends' => $row['sends']];
            }
        }

        return response()->json([
            'summary' => [
                'people'             => count($people),
                'extra_messages'     => array_sum(array_map(fn ($p) => $p['times'] - 1, $people)),
                'same_campaign'      => count(array_filter($people, fn ($p) => $p['type'] === 'same_campaign')),
                'across_campaigns'   => count(array_filter($people, fn ($p) => $p['type'] === 'across_campaigns')),
                'same_name_two_numbers' => count($sameName),
            ],
            'people'    => $people,
            'same_name' => $sameName,
        ]);
    }

    /**
     * Delivery status callback from Kilakona (public, no auth).
     */
    public function deliveryCallback(Request $request, int $campaignId)
    {
        $campaign = SmsCampaign::find($campaignId);
        if (!$campaign) return response()->json(['ok' => false], 404);

        $data = $request->all();

        // Kilakona sends status per phone — field names may vary
        $phone  = $data['msisdn'] ?? $data['phone'] ?? $data['recipient'] ?? null;
        $status = strtolower($data['status'] ?? $data['deliveryStatus'] ?? '');

        if ($phone) {
            $normalized = preg_replace('/\D/', '', $phone);
            $log = SmsLog::where('campaign_id', $campaignId)
                ->where('phone', 'like', "%{$normalized}")
                ->first();

            if ($log) {
                $mapped = match(true) {
                    str_contains($status, 'deliver') => 'delivered',
                    str_contains($status, 'fail')    => 'failed',
                    default                          => 'sent',
                };
                $log->update(['status' => $mapped]);

                $delivered = SmsLog::where('campaign_id', $campaignId)->where('status', 'delivered')->count();
                $failed    = SmsLog::where('campaign_id', $campaignId)->where('status', 'failed')->count();
                $campaign->update([
                    'delivered_count' => $delivered,
                    'failed_count'    => $failed,
                ]);
            }
        }

        return response()->json(['ok' => true]);
    }

    public function campaigns(Request $request)
    {
        $campaigns = SmsCampaign::where('created_by', $request->user()->id)
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($campaigns);
    }

    public function campaignLogs(Request $request, int $id)
    {
        $campaign = SmsCampaign::where('created_by', $request->user()->id)->findOrFail($id);

        $logs = SmsLog::where('campaign_id', $campaign->id)
            ->orderByDesc('id')
            ->paginate(100);

        return response()->json(['campaign' => $campaign, 'logs' => $logs]);
    }

    public function status(Request $request, int $id)
    {
        $campaign = SmsCampaign::where('created_by', $request->user()->id)->findOrFail($id);

        // Optionally pull live delivery report from Kilakona if shoot_id exists
        if ($campaign->shoot_id && $campaign->status !== 'completed') {
            $report = $this->gateway->deliveryReport($campaign->shoot_id);
            if (!empty($report)) {
                // Update counts if gateway returns summary
                $delivered = $report['delivered'] ?? $report['deliveredCount'] ?? null;
                $failed    = $report['failed']    ?? $report['failedCount']    ?? null;
                if ($delivered !== null) $campaign->update(['delivered_count' => (int)$delivered]);
                if ($failed    !== null) $campaign->update(['failed_count'    => (int)$failed]);
                $campaign->refresh();
            }
        }

        return response()->json([
            'campaign_id' => $campaign->id,
            'status'      => $campaign->status,
            'total'       => $campaign->total_recipients,
            'sent'        => $campaign->sent_count,
            'delivered'   => $campaign->delivered_count,
            'failed'      => $campaign->failed_count,
            'pending'     => max(0, $campaign->total_recipients - $campaign->delivered_count - $campaign->failed_count),
            'shoot_id'    => $campaign->shoot_id,
        ]);
    }

    public function balance()
    {
        $result = $this->gateway->balance();

        if (!($result['success'] ?? false)) {
            return response()->json(['success' => false, 'balance' => null, 'error' => $result['error'] ?? 'Gateway error'], 502);
        }

        $body    = $result['data'] ?? [];
        // Kilakona returns: { code, success, message, data: { totalSms: N } }
        $balance = $body['data']['totalSms'] ?? $body['data']['balance'] ?? $body['data']['credits']
                ?? $body['balance'] ?? $body['credits'] ?? $body['sms_balance'] ?? null;

        return response()->json([
            'success' => true,
            'balance' => $balance,
            'raw'     => $body,
        ]);
    }
}
