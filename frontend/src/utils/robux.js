/**
 * Robux go to the account of the player. Every other Roblox package is a gift card with a code. An order that was saved
 * by an older version has no delivery type, and is a gift card too.
 */
export const isRobux = (gameSlug, deliveryType) => gameSlug === 'roblox' && deliveryType === 'api_direct';
