function getApiBase() {
  const customServer = (localStorage.getItem('pos_server_url') || '').trim().replace(/\/+$/, '');
  return customServer ? `${customServer}/api/v1` : '/api/v1';
}

export class ApiError extends Error {
  constructor(message, status, errors = null, data = null) {
    super(message);
    this.status = status;
    this.errors = errors;
    this.data = data;
  }
}

export function getToken() {
  return localStorage.getItem('pos_token') || '';
}

export function setToken(token) {
  if (token) {
    localStorage.setItem('pos_token', token);
  } else {
    localStorage.removeItem('pos_token');
  }
}

async function request(method, path, body = null, options = {}) {
  const headers = {
    Accept: 'application/json',
  };

  const token = getToken();
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  const terminalId = localStorage.getItem('pos_terminal_id');
  if (terminalId) {
    headers['X-Terminal-Id'] = terminalId;
  }

  let fetchBody = undefined;
  if (body instanceof FormData) {
    fetchBody = body;
  } else if (body !== null && body !== undefined) {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }

  const res = await fetch(`${getApiBase()}${path}`, {
    method,
    headers,
    body: fetchBody,
  });

  if (options.blob) {
    if (!res.ok) {
      throw new ApiError('Gagal mengunduh berkas.', res.status);
    }
    return await res.blob();
  }

  const text = await res.text();
  let data = null;
  try {
    data = text ? JSON.parse(text) : null;
  } catch {
    data = { message: text };
  }

  if (!res.ok) {
    if (res.status === 401 && !options.skipAuthRedirect) {
      setToken('');
      if (window.location.pathname !== '/login') {
        window.location.href = '/login';
      }
    }
    const firstValidationErr = data?.errors
      ? Object.values(data.errors).flat()[0]
      : null;
    const msg = firstValidationErr || data?.message || `Permintaan gagal (${res.status})`;
    throw new ApiError(msg, res.status, data?.errors || null, data);
  }

  return data;
}

export const api = {
  get: (path, opts) => request('GET', path, null, opts),
  post: (path, body, opts) => request('POST', path, body, opts),
  put: (path, body, opts) => request('PUT', path, body, opts),
  del: (path, opts) => request('DELETE', path, null, opts),
  download: async (path, filename) => {
    const blob = await request('GET', path, null, { blob: true });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  },
};
