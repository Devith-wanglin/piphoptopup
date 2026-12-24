import km from '../locales/km';

/**
 * A Khmer keyboard types "១២៣". The game and the server only know "123".
 */
export const toLatinDigits = (text) => text.replace(/[០-៩]/g, (digit) => '០១២៣៤៥៦៧៨៩'.indexOf(digit));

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
  ...(!/^\d{6,15}$/.test(playerId) && { playerId: km.player.playerIdRule }),
  ...(hasZone && !/^\d{2,5}$/.test(zoneId) && { zoneId: km.player.zoneIdRule }),
});

/**
 * Same rule as the server: 3 to 20 letters and digits, and one underscore that is not at the start or the end.
 */
export const isRobloxUsername = (text) => /^(?=.{3,20}$)[A-Za-z0-9]+(_[A-Za-z0-9]+)?$/.test(text);

/**
 * Name and ID in one line. For Roblox both are the username, so it appears once.
 */
export const formatPlayer = ({ name, playerId, zoneId }) =>
  name === playerId ? name : `${name} - ${formatPlayerId(playerId, zoneId)}`;

/**
 * Only some games have zones: "123456789 (1234)" for MLBB, "1234567890" for Free Fire.
 */
export const formatPlayerId = (playerId, zoneId) => (zoneId ? `${playerId} (${zoneId})` : playerId);
