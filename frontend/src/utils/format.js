export const formatPrice = (usd, khr) => `$${usd} / ${khr.toLocaleString('en-US')}៛`;

export const formatCountdown = (milliseconds) => {
  const seconds = Math.ceil(milliseconds / 1000);

  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
};
