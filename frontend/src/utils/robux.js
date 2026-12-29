import km from '../locales/km';

/**
 * Robux go to the account of the player. Every other Roblox package is a gift card with a code. An order that was saved
 * by an older version has no delivery type, and is a gift card too.
 */
export const isRobux = (gameSlug, deliveryType) => gameSlug === 'roblox' && deliveryType === 'api_direct';

/** The same for the packages in the admin panel, which have an SKU. The server asks this too, for the storefront. */
export const isRobuxSku = (sku) => sku.startsWith('robux_viaid:');

/** 100 for "robux_viaid:100". NaN for an SKU without an amount. */
export const getRobuxAmount = (sku) => Number(sku.split(':')[1]);

/** Roblox gives accounts without 2-Step Verification a receive limit of 500 Robux a day, so larger packages show the warning. */
export const needsTwoStep = (sku) => getRobuxAmount(sku) > 500;

/** A gift card in Robux is bought from Topix for each order. A card in USD, such as RBX-PIN-10, comes from our own stock. */
export const isRobuxCardSku = (sku) => /^RBX-PIN-\d+ Robux$/.test(sku);

/** In full years, or in days for an account of the first year. */
export const formatAccountAge = ({ ageInDays, ageInYears }) =>
  ageInYears > 0 ? km.robloxAccount.years(ageInYears) : km.robloxAccount.days(ageInDays);
