import axios from 'axios';

// The server may need 20 seconds to create an order: 10 for the player check and 10 for the QR.
const REQUEST_TIMEOUT_MS = 30_000;

const client = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api',
  timeout: REQUEST_TIMEOUT_MS,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
});

// Gives every failed request the `code` and `message` of the API error (API-CONTRACT.md, Section 1).
// Without an API error, `code` is SERVER_ERROR, or NETWORK_ERROR when no answer arrived.
client.interceptors.response.use(
  (response) => response,
  (error) => {
    if (axios.isCancel(error)) {
      return Promise.reject(error);
    }

    const apiError = error.response?.data?.error;
    error.code = apiError?.code ?? (error.response ? 'SERVER_ERROR' : 'NETWORK_ERROR');
    error.message = apiError?.message ?? error.message;
    error.retryAfterSeconds = Number(error.response?.headers?.['retry-after']) || null;

    return Promise.reject(error);
  },
);

export default client;
