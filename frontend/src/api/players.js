import { lookupFreeFire } from './freefire';
import { lookupMlbb } from './mlbb';
import { lookupRoblox } from './roblox';

/**
 * Every game has its own endpoint and field names. The checkout uses one shape for all of them.
 */
const LOOKUPS = {
  mlbb: async ({ playerId, zoneId }) => {
    const player = await lookupMlbb({ user_id: playerId, zone_id: zoneId });

    return { name: player.ign, playerId: player.user_id, zoneId: player.zone_id };
  },
  freefire: async ({ playerId }) => {
    const player = await lookupFreeFire({ uid: playerId });

    return { name: player.nickname, playerId: player.uid, region: player.region };
  },
  roblox: async ({ playerId }) => {
    const account = await lookupRoblox({ username: playerId });

    return {
      name: account.display_name,
      playerId: account.username,
      userId: account.user_id,
      avatarUrl: account.avatar_url,
      ageInDays: account.account_age_days,
      ageInYears: account.account_age_years,
    };
  },
};

export const hasLookup = (gameSlug) => gameSlug in LOOKUPS;

export const lookupPlayer = (gameSlug, ids) => LOOKUPS[gameSlug](ids);
