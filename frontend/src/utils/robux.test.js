import { describe, expect, it } from 'vitest';
import { getRobuxRoute, getRouteStock, isSoldOut, needsTwoStep, parseGamepassId } from './robux';

describe('gamepass', () => {
  it.each([
    ['123456789', '123456789'],
    ['  123456789 ', '123456789'],
    ['១២៣៤៥', '12345'],
    ['https://www.roblox.com/game-pass/123456789/My-Robux', '123456789'],
    ['https://www.roblox.com/km/game-pass/123456789', '123456789'],
    ['roblox.com/game-passes/123456789?x=1', '123456789'],
    // The page on which the customer has just made it. The first number is the experience.
    ['https://create.roblox.com/dashboard/creations/experiences/8888/passes/123456789/sales', '123456789'],
  ])('is found in %s', (text, id) => {
    expect(parseGamepassId(text)).toBe(id);
  });

  it.each([
    '',
    'my pass',
    '0123',
    '12 34',
    '1234567890123456789',
    'https://www.roblox.com/games/123456789/My-Game',
    'https://www.roblox.com/users/156/profile',
    'https://www.roblox.com/game-pass/1234567890123456789',
  ])('is not found in "%s"', (text) => {
    expect(parseGamepassId(text)).toBeNull();
  });
});

describe('routes', () => {
  it('are named by the SKU', () => {
    expect(['robux_viaid:100', 'robux_group:100', 'robux_gamepass:100', 'RBX-PIN-10', 'mlbb:86', undefined].map(getRobuxRoute)).toEqual([
      'instant_transfer',
      'group_payout',
      'gamepass',
      undefined,
      undefined,
      undefined,
    ]);
  });

  it('only have the receive limit of Roblox with Instant Transfer', () => {
    expect(['robux_viaid:500', 'robux_viaid:501', 'robux_group:1000', 'robux_gamepass:1000'].map(needsTwoStep)).toEqual([
      false,
      true,
      false,
      false,
    ]);
  });

  it('have no stock of their own on a server that only knows Instant Transfer', () => {
    const stock = { status: 'out_of_stock', is_live: true };

    expect(isSoldOut(getRouteStock(stock, 'instant_transfer'))).toBe(true);
    expect(isSoldOut(getRouteStock(stock, 'gamepass'))).toBe(false);
    expect(isSoldOut({ ...stock, is_live: false })).toBe(false);
    expect(isSoldOut(null)).toBe(false);
  });
});
