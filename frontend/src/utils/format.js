const USD = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

export const formatPrice = (usd, khr) => `$${usd} / ${khr.toLocaleString('en-US')}៛`;

export const formatUsd = (amount) => USD.format(amount);

export const formatCountdown = (milliseconds) => {
  const seconds = Math.ceil(milliseconds / 1000);

  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
};

/**
 * "2025-01-01T12:30:00Z" becomes "2025-01-01 12:30". The admin panel shows UTC everywhere,
 * because the order filters and the daily report use UTC days.
 */
export const formatUtc = (timestamp) => timestamp?.slice(0, 16).replace('T', ' ');

/**
 * "manual_review" becomes "Manual review".
 */
export const formatStatus = (status) => status.charAt(0).toUpperCase() + status.slice(1).replaceAll('_', ' ');
