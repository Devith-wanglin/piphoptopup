/**
 * Splits an ID copied from the game, such as "123456789 (1234)". Returns null for any other text.
 */
export const splitPlayerId = (text) => {
  const match = text.match(/(\d+)\s*\(\s*(\d+)\s*\)/);

  return match && { userId: match[1], zoneId: match[2] };
};

/**
 * Same rules as the server (API-CONTRACT.md, Section 3.1). Returns one message per wrong field.
 */
export const validatePlayerId = (userId, zoneId) => ({
  ...(!/^\d{6,15}$/.test(userId) && { userId: 'Enter 6 to 15 digits.' }),
  ...(!/^\d{2,5}$/.test(zoneId) && { zoneId: 'Enter 2 to 5 digits.' }),
});
