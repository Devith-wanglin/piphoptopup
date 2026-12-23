/**
 * Splits an ID copied from the game, such as "123456789 (1234)". Returns null for any other text.
 */
export const splitPlayerId = (text) => {
  const match = text.match(/(\d+)\s*\(\s*(\d+)\s*\)/);

  return match && { playerId: match[1], zoneId: match[2] };
};

/**
 * Same rules as the server (API-CONTRACT.md, Section 3). Returns one message per wrong field.
 */
export const validatePlayerId = ({ playerId, zoneId }, hasZone) => ({
  ...(!/^\d{6,15}$/.test(playerId) && { playerId: 'Enter 6 to 15 digits.' }),
  ...(hasZone && !/^\d{2,5}$/.test(zoneId) && { zoneId: 'Enter 2 to 5 digits.' }),
});

/**
 * Only some games have zones: "123456789 (1234)" for MLBB, "1234567890" for Free Fire.
 */
export const formatPlayerId = (playerId, zoneId) => (zoneId ? `${playerId} (${zoneId})` : playerId);
