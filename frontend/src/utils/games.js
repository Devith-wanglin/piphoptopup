/**
 * All games of the shop, for the admin panel and the order history. GET /games only lists the active ones, but
 * an admin and a customer also need the orders of a game that is switched off, and an admin its packages.
 */
export const GAMES = [
  { slug: 'mlbb', name: 'Mobile Legends' },
  { slug: 'freefire', name: 'Free Fire' },
  { slug: 'roblox', name: 'Roblox' },
];

export const getGameName = (slug) => GAMES.find((game) => game.slug === slug)?.name ?? slug;
