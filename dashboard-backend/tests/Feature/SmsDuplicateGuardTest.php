<?php

namespace Tests\Feature;

use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\SmsGatewayService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SmsDuplicateGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'sms.api_key' => '', 'sms.api_secret' => '', 'sms.recent_hours' => 24]);
        DB::purge('sqlite');
        \Illuminate\Support\Facades\Schema::create('users', fn ($t) => $t->id()); // only so created_by can reference it
        DB::table('users')->insert(['id' => 7]);
        foreach (['2026_10_06_000001_create_sms_campaigns_table.php', '2026_10_06_000002_add_shoot_id_to_sms_campaigns.php', '2026_12_21_100000_add_duplicate_guard_to_sms_campaigns.php'] as $f) {
            (require database_path("migrations/{$f}"))->up();
        }
        $user = new User(['name' => 'Sender', 'email' => 's@x.test']);
        $user->forceFill(['id' => 7]);
        Sanctum::actingAs($user);
    }

    private function send(array $phones, array $extra = [])
    {
        return $this->postJson('/api/v1/sms/send', $extra + [
            'title' => 'T', 'message' => 'Hello',
            'recipients' => array_map(fn ($p) => ['phone' => $p, 'name' => 'N '.$p], $phones),
        ]);
    }

    public function test_same_number_in_different_formats_is_sent_once(): void
    {
        $r = $this->send(['0655285285', '255655285285', '+255 655 285 285', '0712345678'])->assertOk();
        $this->assertSame(2, $r->json('total'));
        $this->assertSame(2, $r->json('duplicates_removed'));
        $this->assertSame(2, SmsLog::count());
    }

    public function test_numbers_messaged_recently_are_skipped_by_a_second_campaign(): void
    {
        $this->send(['0655285285', '0712345678'])->assertOk();
        $r = $this->send(['0655285285', '0788000111'])->assertOk();
        $this->assertSame(1, $r->json('total'));
        $this->assertSame(1, $r->json('skipped'));
        $this->assertSame(0, SmsLog::whereRaw('substr(phone,-9) = ?', ['655285285'])->count() - 1);

        $again = $this->send(['0655285285'])->assertOk();
        $this->assertSame('skipped', $again->json('status'));
        $this->assertSame(3, SmsCampaign::count() + 1); // no third campaign was created
    }

    public function test_skip_window_can_be_switched_off(): void
    {
        config(['sms.recent_hours' => 0]);
        $this->send(['0655285285'])->assertOk();
        $this->assertSame(1, $this->send(['0655285285'])->json('total'));
    }

    public function test_same_idempotency_key_returns_the_first_campaign(): void
    {
        $first = $this->send(['0655285285'], ['idempotency_key' => 'abc-1'])->assertOk();
        $second = $this->send(['0655285285', '0799999999'], ['idempotency_key' => 'abc-1'])->assertOk();
        $this->assertSame($first->json('campaign_id'), $second->json('campaign_id'));
        $this->assertTrue($second->json('repeated_request'));
        $this->assertSame(1, SmsCampaign::count());
        $this->assertSame(1, SmsLog::count());
    }

    public function test_gateway_timeout_is_unconfirmed_and_blocks_a_resend(): void
    {
        $this->mock(SmsGatewayService::class, fn ($m) => $m->shouldReceive('sendBulk')->andReturn(['success' => false, 'error' => 'cURL error 28', 'uncertain' => true]));
        $this->send(['0655285285'])->assertStatus(202)->assertJsonPath('status', 'uncertain');
        $this->assertTrue((bool) SmsCampaign::first()->uncertain);

        $this->assertSame('skipped', $this->send(['0655285285'])->json('status'));
    }

    public function test_clear_gateway_failure_can_be_retried(): void
    {
        $this->mock(SmsGatewayService::class, fn ($m) => $m->shouldReceive('sendBulk')->andReturn(['success' => false, 'error' => 'bad key', 'uncertain' => false]));
        $this->send(['0655285285'])->assertStatus(502);
        $this->assertSame(1, $this->send(['0655285285'])->status() === 502 ? 1 : 0); // not blocked: tried again
        $this->assertSame(2, SmsCampaign::count());
    }

    public function test_duplicates_report_lists_who_got_two_with_campaign_and_date(): void
    {
        config(['sms.recent_hours' => 0]);
        $this->send(['0655285285', '0712345678'], ['title' => 'First'])->assertOk();
        $this->send(['0655285285'], ['title' => 'Second'])->assertOk();

        $report = $this->getJson('/api/v1/sms/duplicates')->assertOk();
        $this->assertSame(1, $report->json('summary.people'));
        $this->assertSame(1, $report->json('summary.extra_messages'));
        $this->assertSame('across_campaigns', $report->json('people.0.type'));
        $this->assertSame(['First', 'Second'], array_column($report->json('people.0.sends'), 'campaign_title'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $report->json('people.0.sends.0.campaign_date'));
    }

    public function test_same_person_on_two_numbers_is_reported(): void
    {
        $this->postJson('/api/v1/sms/send', ['title' => 'T', 'message' => 'Hi', 'recipients' => [
            ['phone' => '0655285285', 'name' => 'Debora D'], ['phone' => '0712345678', 'name' => 'debora d'],
        ]])->assertOk();
        $report = $this->getJson('/api/v1/sms/duplicates')->assertOk();
        $this->assertSame(1, $report->json('summary.same_name_two_numbers'));
        $this->assertSame(0, $report->json('summary.people'));
    }
}
