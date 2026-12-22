import adminClient from './client';

export const getDailyReport = (date) =>
  adminClient.get('/reports/daily', { params: { date } }).then((r) => r.data.data);
