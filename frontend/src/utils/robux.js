import km from '../locales/km';
import { toLatinDigits } from './playerId';

/**
 * Robux go to the account of the player. Every other Roblox package is a gift card with a code. An order that was saved
 * by an older version has no delivery type, and is a gift card too.
 */
export const isRobux = (gameSlug, deliveryType) => gameSlug === 'roblox' && deliveryType === 'api_direct';

/** The ways in which Robux reach an account, in the order in which customers see them. The API uses the same names. */
export const INSTANT = 'instant_transfer';
export const GROUP = 'group_payout';
export const GAMEPASS = 'gamepass';

export const ROBUX_ROUTES = [INSTANT, GROUP, GAMEPASS];

export const ROUTE_NAMES = { [INSTANT]: 'Instant Transfer', [GROUP]: 'Group Payout', [GAMEPASS]: 'Gamepass' };

const ROUTES_BY_SKU = { robux_viaid: INSTANT, robux_group: GROUP, robux_gamepass: GAMEPASS };

/** By which route the Robux of a package are sent. Undefined for every package that is not Robux. */
export const getRobuxRoute = (sku) => ROUTES_BY_SKU[sku?.split(':')[0]];

/** The live stock of one route. A server without routes only knows Instant Transfer. */
export const getRouteStock = (stock, route) => stock?.routes?.[route] ?? (route === INSTANT ? stock : null);

/**
 * Whether the server would refuse this many Robux now. `also_available` has the amounts that customers can buy although the pool is
 * too small for them. Only a live number may stop a sale.
 */
export const isTooMany = (routeStock, robux) =>
  Boolean(routeStock?.is_live) &&
  robux > (routeStock.max_order_robux ?? routeStock.available_robux ?? Infinity) &&
  !routeStock.also_available?.includes(robux);

/** The pool is empty, and the amounts that are left arrive in minutes and not in seconds. */
export const isSlower = (routeStock) =>
  Boolean(routeStock?.is_live) && routeStock.available_robux === 0 && routeStock.also_available?.length > 0;

/** Only a live answer may stop a sale. Without one, the server still checks the stock before every order. */
export const isSoldOut = (routeStock) => Boolean(routeStock?.is_live) && routeStock.status === 'out_of_stock';

/** The number of a gamepass, out of its link or alone. Null when there is none. */
export const parseGamepassId = (text) => {
  const value = toLatinDigits(text.trim());
  const [, id] = value.match(/pass(?:es)?\/([1-9]\d{0,17})(?!\d)/) ?? value.match(/^([1-9]\d{0,17})$/) ?? [];

  return id ?? null;
};

/** 100 for "robux_viaid:100". NaN for an SKU without an amount. */
export const getRobuxAmount = (sku) => Number(sku.split(':')[1]);

/**
 * Roblox gives accounts without 2-Step Verification a receive limit of 500 Robux a day, so larger packages show the
 * warning. It only counts for Instant Transfer.
 */
export const needsTwoStep = (sku) => getRobuxRoute(sku) === INSTANT && getRobuxAmount(sku) > 500;

/** Such a gift card is bought from a supplier for each order. Our own stock only has cards in USD, such as RBX-PIN-10. */
export const isBoughtCardSku = (sku) => /^RBX-PIN-\d+ (Robux|[A-Z]{3})$/.test(sku);

/** In full years, or in days for an account of the first year. */
export const formatAccountAge = ({ ageInDays, ageInYears }) =>
  ageInYears > 0 ? km.robloxAccount.years(ageInYears) : km.robloxAccount.days(ageInDays);
