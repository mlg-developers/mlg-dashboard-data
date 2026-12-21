<script setup>
import { computed, onMounted, ref } from 'vue'

// Everyone who received more than one SMS, with the campaign and the date of each message.

async function smsRequest(path) {
  const token = localStorage.getItem('mnh_token')
  const res = await fetch(`/api/v1${path}`, {
    headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(data?.message || `HTTP ${res.status}`)
  return data
}

const from = ref('')
const to = ref('')
const query = ref('')
const view = ref('people') // people | names
const typeFilter = ref('') // '' | same_campaign | across_campaigns
const loading = ref(true)
const error = ref('')
const report = ref({ summary: {}, people: [], same_name: [] })

const load = async () => {
  loading.value = true
  error.value = ''
  try {
    const params = new URLSearchParams()
    if (from.value) params.set('from', from.value)
    if (to.value) params.set('to', to.value)
    report.value = await smsRequest(`/sms/duplicates${params.toString() ? `?${params}` : ''}`)
  } catch (failure) {
    error.value = failure.message
  } finally {
    loading.value = false
  }
}
onMounted(load)

const norm = (text) => String(text || '').toLowerCase()
const people = computed(() => {
  const q = norm(query.value).trim()
  return report.value.people.filter(
    (p) => (!typeFilter.value || p.type === typeFilter.value) && (!q || norm(p.name).includes(q) || norm(p.phone).includes(q)),
  )
})
const names = computed(() => {
  const q = norm(query.value).trim()
  return report.value.same_name.filter((p) => !q || norm(p.name).includes(q) || p.numbers.some((n) => norm(n).includes(q)))
})

const when = (iso) => {
  if (!iso) return '—'
  const d = new Date(String(iso).replace(' ', 'T'))
  return Number.isNaN(d.getTime())
    ? iso
    : d.toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}
const typeLabel = (type) => (type === 'same_campaign' ? 'Twice in one campaign' : 'In different campaigns')

// CSV of what is on screen (one line per message sent)
const exportCsv = () => {
  const rows = [['Name', 'Phone', 'Times received', 'Type', 'Campaign', 'Campaign date', 'Status']]
  const list = view.value === 'people' ? people.value : names.value
  list.forEach((p) =>
    p.sends.forEach((s) =>
      rows.push([p.name || '', view.value === 'people' ? p.phone : p.numbers.join(' / '), p.times, view.value === 'people' ? typeLabel(p.type) : 'Same name, different numbers', s.campaign_title, when(s.campaign_date), s.status]),
    ),
  )
  const csv = rows.map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\r\n')
  const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }))
  const a = document.createElement('a')
  a.href = url
  a.download = 'sms-duplicates.csv'
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <div class="dup">
    <header class="dup-bar">
      <div>
        <router-link :to="{ name: 'SmsManagement' }" class="dup-back">← SMS Management</router-link>
        <h1>Duplicate SMS</h1>
        <p>People who received more than one message, with the campaign and date of each.</p>
      </div>
      <button type="button" class="dup-btn" :disabled="loading || !(view === 'people' ? people.length : names.length)" @click="exportCsv">⬇ Export CSV</button>
    </header>

    <section class="dup-filters">
      <label><span>From</span><input v-model="from" type="date" @change="load" /></label>
      <label><span>To</span><input v-model="to" type="date" @change="load" /></label>
      <label class="grow"><span>Search name or phone</span><input v-model="query" type="search" placeholder="Search…" /></label>
      <label>
        <span>Type</span>
        <select v-model="typeFilter" :disabled="view !== 'people'">
          <option value="">All</option>
          <option value="same_campaign">Twice in one campaign</option>
          <option value="across_campaigns">In different campaigns</option>
        </select>
      </label>
      <button type="button" class="dup-btn" :disabled="loading" @click="load">↻ Reload</button>
    </section>

    <section class="dup-tiles">
      <div class="tile"><b>{{ report.summary.people ?? 0 }}</b><span>People with 2+ SMS</span></div>
      <div class="tile warn"><b>{{ report.summary.extra_messages ?? 0 }}</b><span>Extra messages sent</span></div>
      <div class="tile"><b>{{ report.summary.across_campaigns ?? 0 }}</b><span>In different campaigns</span></div>
      <div class="tile"><b>{{ report.summary.same_campaign ?? 0 }}</b><span>Twice in one campaign</span></div>
      <div class="tile info"><b>{{ report.summary.same_name_two_numbers ?? 0 }}</b><span>Same name, 2 numbers</span></div>
    </section>

    <nav class="dup-tabs">
      <button type="button" :class="{ active: view === 'people' }" @click="view = 'people'">Same number ({{ people.length }})</button>
      <button type="button" :class="{ active: view === 'names' }" @click="view = 'names'">Same name, different numbers ({{ names.length }})</button>
    </nav>

    <p v-if="error" class="dup-error">{{ error }}</p>
    <p v-else-if="loading" class="dup-muted">Loading…</p>

    <div v-else class="dup-card">
      <p v-if="!(view === 'people' ? people.length : names.length)" class="dup-muted pad">No duplicates found for these filters. 🎉</p>

      <table v-if="view === 'people' && people.length">
        <thead>
          <tr><th>#</th><th>Name</th><th>Phone</th><th class="c">Times</th><th>Type</th><th>Campaigns and dates</th></tr>
        </thead>
        <tbody>
          <tr v-for="(p, i) in people" :key="p.phone">
            <td class="muted">{{ i + 1 }}</td>
            <td><b>{{ p.name || '—' }}</b></td>
            <td class="mono">{{ p.phone }}</td>
            <td class="c"><span class="times">{{ p.times }}×</span></td>
            <td><span class="badge" :class="p.type">{{ typeLabel(p.type) }}</span></td>
            <td>
              <div class="sends">
                <span v-for="(s, k) in p.sends" :key="k" class="send" :class="s.status">
                  <b>{{ s.campaign_title }}</b> · {{ when(s.campaign_date) }}
                  <em v-if="s.status === 'unconfirmed'">unconfirmed</em>
                </span>
              </div>
            </td>
          </tr>
        </tbody>
      </table>

      <table v-if="view === 'names' && names.length">
        <thead>
          <tr><th>#</th><th>Name</th><th>Numbers</th><th class="c">Times</th><th>Campaigns and dates</th></tr>
        </thead>
        <tbody>
          <tr v-for="(p, i) in names" :key="p.name">
            <td class="muted">{{ i + 1 }}</td>
            <td><b>{{ p.name }}</b></td>
            <td class="mono">{{ p.numbers.join(' · ') }}</td>
            <td class="c"><span class="times">{{ p.times }}×</span></td>
            <td>
              <div class="sends">
                <span v-for="(s, k) in p.sends" :key="k" class="send">
                  <b>{{ s.campaign_title }}</b> · {{ when(s.campaign_date) }} · <span class="mono">{{ s.phone }}</span>
                </span>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.dup {
  --g: #007f3e;
  --ink: #1b1d3a;
  --muted: #6c757d;
  --line: #e6e8ef;
  padding: 1rem 0 3rem;
  color: var(--ink);
  font-size: 0.85rem;
}
.dup-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 0.8rem;
}
.dup-bar h1 {
  margin: 0.2rem 0 0;
  font-size: 1.3rem;
}
.dup-bar p {
  margin: 0.15rem 0 0;
  color: var(--muted);
}
.dup-back {
  color: var(--g);
  font-weight: 600;
  text-decoration: none;
}
.dup-btn {
  height: 2rem;
  padding: 0 0.9rem;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
  font-weight: 600;
  cursor: pointer;
}
.dup-btn:disabled {
  opacity: 0.5;
  cursor: default;
}
.dup-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 0.6rem;
  margin-top: 1rem;
  padding: 0.6rem 0.8rem;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: #fff;
}
.dup-filters label {
  display: grid;
  gap: 0.15rem;
  min-width: 9rem;
}
.dup-filters label.grow {
  flex: 1 1 14rem;
}
.dup-filters label span {
  color: var(--muted);
  font-size: 0.65rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}
.dup-filters input,
.dup-filters select {
  box-sizing: border-box;
  height: 2rem;
  padding: 0 0.5rem;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
  color: var(--ink);
  font: inherit;
}
.dup-tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
  gap: 0.6rem;
  margin-top: 0.8rem;
}
.tile {
  display: grid;
  padding: 0.5rem 0.9rem;
  border: 1px solid var(--line);
  border-left: 5px solid var(--g);
  border-radius: 12px;
  background: #fff;
}
.tile.warn {
  border-left-color: #e42424;
}
.tile.info {
  border-left-color: #2563eb;
}
.tile b {
  font-size: 1.4rem;
  font-variant-numeric: tabular-nums;
}
.tile span {
  color: var(--muted);
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}
.dup-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin-top: 1rem;
}
.dup-tabs button {
  padding: 0.35rem 0.9rem;
  border: 1px solid var(--line);
  border-radius: 999px;
  background: #fff;
  font-weight: 600;
  cursor: pointer;
}
.dup-tabs button.active {
  border-color: var(--g);
  background: var(--g);
  color: #fff;
}
.dup-card {
  margin-top: 0.6rem;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: #fff;
  overflow-x: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
}
th,
td {
  padding: 0.4rem 0.6rem;
  border-top: 1px solid var(--line);
  text-align: left;
  vertical-align: top;
}
th {
  border-top: 0;
  color: var(--muted);
  font-size: 0.66rem;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}
tbody tr:nth-child(odd) {
  background: #fafbfc;
}
.c {
  text-align: center;
}
.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 0.78rem;
}
.muted,
.dup-muted {
  color: var(--muted);
}
.pad {
  padding: 1rem;
  margin: 0;
}
.times {
  padding: 0.1rem 0.5rem;
  border-radius: 999px;
  background: #fde8e8;
  color: #9b1c1c;
  font-weight: 800;
}
.badge {
  display: inline-block;
  padding: 0.1rem 0.5rem;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 700;
  white-space: nowrap;
}
.badge.across_campaigns {
  background: #fff4d6;
  color: #8a5a00;
}
.badge.same_campaign {
  background: #dfe9ff;
  color: #1d4ed8;
}
.sends {
  display: flex;
  flex-wrap: wrap;
  gap: 0.3rem;
}
.send {
  padding: 0.1rem 0.5rem;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
  font-size: 0.74rem;
}
.send em {
  margin-left: 0.3rem;
  color: #9b1c1c;
  font-style: normal;
  font-weight: 700;
}
.dup-error {
  margin-top: 0.8rem;
  padding: 0.6rem 0.8rem;
  border-radius: 8px;
  background: #fde8e8;
  color: #9b1c1c;
}
</style>
