const USD = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

export const formatKhr = (amount) => `${amount.toLocaleString('en-US')}៛`;

export const formatPrice = (usd, khr) => `$${usd} / ${formatKhr(khr)}`;

export const formatUsd = (amount) => USD.format(amount);

export const formatCountdown = (milliseconds) => {
  const seconds = Math.ceil(milliseconds / 1000);

  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
};

// Cambodia has no summer time, so the difference to UTC never changes.
const KH_OFFSET_MS = 7 * 60 * 60 * 1000;

const toKhIsoString = (milliseconds) => new Date(milliseconds + KH_OFFSET_MS).toISOString();

/**
 * "2025-01-01T12:30:00Z" becomes "2025-01-01 19:30". The admin panel shows the time in Cambodia everywhere,
 * wherever the admin is, because order numbers, order filters and the daily report use Cambodian days.
 */
export const formatKhTime = (timestamp) =>
  timestamp ? toKhIsoString(Date.parse(timestamp)).slice(0, 16).replace('T', ' ') : null;

/** Only the day, for example "2025-01-01". */
export const formatKhDate = (timestamp) => formatKhTime(timestamp).slice(0, 10);

export const getKhToday = () => toKhIsoString(Date.now()).slice(0, 10);
