import { AxiosError } from 'axios';

export const ok = (data, status = 200) => ({ status, data, headers: {} });

export const fail = (status, code, { headers = {}, details } = {}) => ({
  status,
  data: { error: { code, message: code, details } },
  headers,
});

export const OFFLINE = null;

// The client asks for it before every order, login and logout. A test can still give another answer.
const CSRF_COOKIE = { 'GET /sanctum/csrf-cookie': [ok(null, 204)] };

/**
 * Answers the requests of an API client instead of the server. `answers` maps "GET /orders" to a list of answers.
 * Each request takes the next answer, and the last answer repeats. An answer can be a promise, for a slow server.
 */
export const createFakeApi = (answers) => {
  const requests = [];

  const adapter = async (config) => {
    const url = `${config.method.toUpperCase()} ${config.url}`;
    const queue = answers[url] ?? CSRF_COOKIE[url];
    const nextAnswer = queue.length > 1 ? queue.shift() : queue[0];

    requests.push({
      url,
      params: config.params,
      body: config.data && JSON.parse(config.data),
      token: config.headers.Authorization,
      idempotencyKey: config.headers['Idempotency-Key'],
    });
    const answer = await nextAnswer;
    if (answer === OFFLINE) {
      throw new AxiosError('Network Error', 'ERR_NETWORK', config);
    }
    if (answer.status >= 400) {
      throw new AxiosError('Request failed', 'ERR_BAD_REQUEST', config, null, { ...answer, config });
    }

    return { ...answer, config };
  };

  return { adapter, requests };
};
