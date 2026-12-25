const DEFAULT_AGENT_URL = 'http://127.0.0.1:18789';

export function getPrintAgentUrl() {
  return (localStorage.getItem('pos_print_agent_url') || DEFAULT_AGENT_URL).trim().replace(/\/+$/, '');
}

async function agentRequest(method, path, body = null, timeoutMs = 4500) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const res = await fetch(`${getPrintAgentUrl()}${path}`, {
      method,
      headers: {
        Accept: 'application/json',
        ...(body ? { 'Content-Type': 'application/json' } : {}),
      },
      body: body ? JSON.stringify(body) : undefined,
      signal: controller.signal,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data?.message || `Print Agent gagal (${res.status})`);
    }
    return data;
  } catch (e) {
    if (e.name === 'AbortError' || e instanceof TypeError) {
      throw new Error(
        'TokoKu Print Agent tidak terdeteksi di PC ini (127.0.0.1:18789). Jalankan TokoKu Print Agent terlebih dahulu.',
      );
    }
    throw e;
  } finally {
    clearTimeout(timer);
  }
}

export async function checkPrintAgent() {
  try {
    return await agentRequest('GET', '/health', null, 1800);
  } catch {
    return null;
  }
}

export async function listLocalUsbPrinters() {
  return agentRequest('GET', '/printers', null, 3000);
}

export async function printRawViaAgent(escposBase64, printerName = '') {
  return agentRequest('POST', '/print', {
    printer_name: printerName || '',
    escpos_base64: escposBase64,
  });
}

export async function openDrawerViaAgent(printerName = '') {
  return agentRequest('POST', '/open-drawer', {
    printer_name: printerName || '',
  });
}

export async function testPrintViaAgent(printerName = '') {
  return agentRequest('POST', '/test-print', {
    printer_name: printerName || '',
  });
}
