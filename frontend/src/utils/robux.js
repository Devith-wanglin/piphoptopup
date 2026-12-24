import km from '../locales/km';

/**
 * Robux go to the account of the player. Every other Roblox package is a gift card with a code. An order that was saved
 * by an older version has no delivery type, and is a gift card too.
 */
export const isRobux = (gameSlug, deliveryType) => gameSlug === 'roblox' && deliveryType === 'api_direct';

/** The same for the packages in the admin panel, which have an SKU. The server asks this too, for the storefront. */
export const isRobuxSku = (sku) => sku.startsWith('robux_viaid:');

/** In full years, or in days for an account of the first year. */
export const formatAccountAge = ({ ageInDays, ageInYears }) =>
  ageInYears > 0 ? km.robloxAccount.years(ageInYears) : km.robloxAccount.days(ageInDays);
