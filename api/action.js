import { admin, getUser, log } from './_lib/auth.js'
import { dec } from './_lib/crypto.js'
export default async function handler(req, res) {
  const u = await getUser(req); if (!u) return res.status(401).end('Login + 2-step verification required')
  const { site_id, action, plugin } = req.body || {}
  if (!['clear_cache', 'cleanup_db', 'update_plugin'].includes(action)) return res.status(400).end('Bad action')
  if (action === 'update_plugin' && !/^[\w.\-]+(\/[\w.\-]+\.php)?$/.test(plugin || '')) return res.status(400).end('Bad plugin')
  const { data } = await admin().from('sites').select('url,wp_key').eq('id', site_id).single()
  const key = dec(data?.wp_key)
  if (!key) return res.status(400).end('No WP key')
  const r = await fetch(`${data.url}/wp-json/wpdash/v1/action`, { method: 'POST', signal: AbortSignal.timeout(55000),
    headers: { 'x-wpdash-key': key, 'content-type': 'application/json' }, body: JSON.stringify({ action, plugin }) }).catch(() => null)
  const out = r ? await r.json().catch(() => ({})) : { ok: false, message: 'Site did not respond' }
  const ok = !!r && r.ok && out.ok !== false
  await log(u, action, `${data.url} ${plugin || ''} (${ok ? 'ok' : 'failed'})`.replace('  ', ' '))
  res.status(ok ? 200 : 502).json({ ok, message: out.message || '' })
}
