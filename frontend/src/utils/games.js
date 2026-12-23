/**
 * All games of the shop, for the admin panel. GET /games only lists the active ones, but an admin also needs
 * the orders and the packages of a game that is switched off.
 */
export const GAMES = [
  { slug: 'mlbb', name: 'Mobile Legends' },
  { slug: 'freefire', name: 'Free Fire' },
  { slug: 'roblox', name: 'Roblox' },
];

export const getGameName = (slug) => GAMES.find((game) => game.slug === slug)?.name ?? slug;
