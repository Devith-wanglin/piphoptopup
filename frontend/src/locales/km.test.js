import { describe, expect, it } from 'vitest';
import page from '../../index.html?raw';
import { formatCode } from '../utils/codes';
import { getErrorMessage } from '../utils/errorMessages';
import { translate } from '../utils/translate';
import km from './km';
import kmAdmin from './kmAdmin';

const LOCALES = { km, kmAdmin };

const SOURCES = import.meta.glob(['../**/*.{js,jsx}', '!./*'], { query: '?raw', import: 'default', eager: true });

/** Every text with its path, for example ['km.player.check', '...']. Texts with a gap get a sample value. */
const listTexts = (value, path) => {
  if (value instanceof RegExp) {
    return [];
  }
  if (typeof value === 'object') {
    return Object.entries(value).flatMap(([key, child]) => listTexts(child, `${path}.${key}`));
  }

  return [[path, typeof value === 'function' ? value('X', 'Y') : value]];
};

const TEXTS = Object.entries(LOCALES).flatMap(([name, locale]) => listTexts(locale, name));

/** The paths that a file uses, for example "km.player.check", or "km.errors" for a text that is chosen by its code. */
const listPaths = (source) =>
  [...source.matchAll(/\bkm\w*(?:\.\w+)+/g)].map(([path]) => path.replace(/\.(map|find)$/, ''));

const find = (path) => path.split('.').reduce((value, key) => value?.[key], LOCALES);

describe('Khmer texts', () => {
  it('are Khmer', () => {
    expect(TEXTS.filter(([, text]) => !/\p{Script=Khmer}/u.test(text))).toEqual([]);
    expect(page).toMatch('<html lang="km">');
  });

  // Two of these pairs look the same on the screen, but a search does not find one with the other.
  it.each([
    ['ទូទាត់', 'បង់ប្រាក់'],
    ['កុម្ម៉ង់', 'បញ្ជាទិញ'],
    ['ម្តង', 'ម្ដង'],
    ['ប្តូរ', 'ប្ដូរ'],
  ])('never say %s for %s', (word) => {
    const isOwnersChoice = (path) => path.startsWith('km.paymentMethod.');

    expect(TEXTS.filter(([path, text]) => text.includes(word) && !isOwnersChoice(path))).toEqual([]);
  });

  it('have no invisible characters', () => {
    expect(TEXTS.filter(([, text]) => /[\u00A0\u200B-\u200F\uFEFF]/.test(text))).toEqual([]);
  });

  it('exist for every path in the code', () => {
    const missing = Object.entries(SOURCES).flatMap(([file, source]) =>
      listPaths(source).filter((path) => find(path) === undefined).map((path) => `${file}: ${path}`),
    );

    expect(missing).toEqual([]);
  });

  it('are all used', () => {
    const used = Object.entries(SOURCES).flatMap(([file, source]) => (file.includes('.test.') ? [] : listPaths(source)));
    const isUsed = (path) => used.some((usedPath) => path === usedPath || path.startsWith(`${usedPath}.`));

    expect(TEXTS.map(([path]) => path).filter((path) => !isUsed(path))).toEqual([]);
  });
});

describe('error messages', () => {
  // All codes of API-CONTRACT.md, Section 1, that can reach the browser, and NETWORK_ERROR from the API client.
  it.each([
    'VALIDATION_FAILED',
    'INVALID_PLAYER',
    'LOOKUP_UNAVAILABLE',
    'PACKAGE_NOT_FOUND',
    'GAME_NOT_FOUND',
    'PAYMENT_UNAVAILABLE',
    'ORDER_NOT_FOUND',
    'ORDER_ALREADY_PAID',
    'ORDER_EXPIRED',
    'PIN_OUT_OF_STOCK',
    'OUT_OF_STOCK',
    'SUPPLIER_CHECK_UNAVAILABLE',
    'DELIVERY_UNAVAILABLE',
    'ACCOUNT_BANNED',
    'ACCOUNT_NOT_ELIGIBLE',
    'ACCOUNT_RECEIVE_LIMIT',
    'GROUP_NOT_ELIGIBLE',
    'GAMEPASS_NOT_FOUND',
    'GAMEPASS_NOT_OWNED',
    'GAMEPASS_USED',
    'GAMEPASS_NOT_FOR_SALE',
    'GAMEPASS_WRONG_PRICE',
    'RATE_LIMITED',
    'IDEMPOTENCY_KEY_REUSED',
    'CSRF_TOKEN_MISMATCH',
    'UNAUTHENTICATED',
    'FORBIDDEN',
    'NETWORK_ERROR',
  ])('explain %s', (code) => {
    expect(getErrorMessage({ code, message: 'English text' })).toBe(km.errors[code]);
    expect(km.errors[code]).not.toBe(km.errors.SERVER_ERROR);
  });

  // A customer must never learn who the supplier is, nor see an internal error.
  it.each(['OUT_OF_STOCK', 'SUPPLIER_CHECK_UNAVAILABLE'])('never name a supplier or an internal problem in %s', (code) => {
    expect(km.errors[code]).toMatch(/\p{Script=Khmer}/u);
    expect(km.errors[code]).not.toMatch(/[A-Za-z]/);
  });

  it('never show the English text of an unknown error', () => {
    expect(getErrorMessage({ code: 'NEW_CODE', message: 'English text' })).toBe(km.errors.SERVER_ERROR);
  });
});

describe('codes in the admin panel', () => {
  it.each([
    ['order', ['pending_payment', 'paid', 'processing', 'completed', 'manual_review', 'failed']],
    ['payment', ['verified', 'late_payment', 'duplicate_payment', 'amount_mismatch']],
    ['delivery', ['success', 'failed', 'api_direct', 'pin_stock']],
    ['PIN', ['available', 'reserved', 'used', 'void']],
    ['failure', ['payment_expired', 'supplier_failed', 'out_of_stock', 'supplier_check_unavailable', 'unsupported_value', 'delivery_unclear']],
  ])('have a Khmer text for every %s', (_, codes) => {
    expect(codes.filter((code) => !/\p{Script=Khmer}/u.test(formatCode(code)))).toEqual([]);
  });

  it('stay readable when they are new', () => {
    expect(formatCode('new_status')).toBe('New status');
  });
});

describe('texts of the server', () => {
  it.each([
    ['2195 Diamonds', 'ពេជ្រ 2195 គ្រាប់'],
    ['$10 Gift Card', 'កាត Roblox $10'],
    ['1000 Robux Gift Card', 'កាត Roblox 1000 Robux'],
    ['1-5 seconds', '1-5 វិនាទី'],
    ['1-3 minutes', '1-3 នាទី'],
    ['Up to 7 days', 'យ៉ាងយូរ 7 ថ្ងៃ'],
    ['5-7 days', '5-7 ថ្ងៃ'],
    ['A few minutes', 'ប៉ុន្មាននាទី'],
    ['First top-up bonus', 'បន្ថែមពេជ្រ ពេលបញ្ចូលលើកដំបូង'],
    ['Max stack 10 weeks', 'ទិញបន្តគ្នាបានយ៉ាងច្រើន 10 សប្ដាហ៍'],
    ['Gift card code. You redeem it yourself at roblox.com/redeem', 'អ្នកទទួលបានលេខកូដកាត Roblox។ អ្នកបំពេញវាដោយខ្លួនឯងនៅ roblox.com/redeem'],
    ['Gift card code in USD. You redeem it yourself at roblox.com/redeem', 'អ្នកទទួលបានលេខកូដកាត Roblox។ អ្នកបំពេញវាដោយខ្លួនឯងនៅ roblox.com/redeem'],
  ])('translates %s', (english, khmer) => {
    expect(translate(english)).toBe(khmer);
  });

  it.each(['Weekly Diamond Pass', '100 Robux', '100 Diamonds + 10 Bonus', 'ពេជ្រ 100', null])('keeps %s', (text) => {
    expect(translate(text)).toBe(text);
  });
});
