// Minimal client for the AI District worker API. The token is only ever sent to AID_URL.
export class Api {
  constructor(baseUrl, token) {
    if (!baseUrl || !token) throw new Error('AID_URL and AID_WORKER_TOKEN are required');
    this.base = baseUrl.replace(/\/+$/, '');
    this.token = token;
  }

  async post(path, body = {}) {
    const res = await fetch(`${this.base}/api/worker/${path}`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        Authorization: `Bearer ${this.token}`,
        'X-Worker-Token': this.token,
      },
      body: JSON.stringify(body),
      signal: AbortSignal.timeout(60_000),
    });
    let data;
    try {
      data = await res.json();
    } catch {
      throw new Error(`AI District returned HTTP ${res.status} (not JSON)`);
    }
    if (!res.ok || !data.ok) throw new Error(`AI District API ${path}: ${data.error || res.status}`);
    return data;
  }

  heartbeat(version, sessionState, message) {
    return this.post('heartbeat', { version, session_state: sessionState, message });
  }
  session(state, message) {
    return this.post('session', { state, message });
  }
  claim() {
    return this.post('claim').then((d) => d.command);
  }
  finish(id, ok, message) {
    return this.post(`commands/${id}/finish`, { ok, message });
  }
  syncStart(commandId) {
    return this.post('sync/start', { command_id: commandId }).then((d) => d.run_id);
  }
  syncItems(runId, items) {
    return this.post(`sync/${runId}/items`, { items });
  }
  thread(itemId, messages) {
    return this.post('thread', { item_id: itemId, messages });
  }
  syncFinish(runId, payload) {
    return this.post(`sync/${runId}/finish`, payload);
  }
}
