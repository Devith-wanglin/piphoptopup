import km from '../locales/km';

/**
 * The Khmer text for a name or a note that the server sends in English. Any other text is returned unchanged.
 */
export const translate = (text) => {
  const match = km.serverTexts.find(([english]) => english.test(text));

  return match ? text.replace(...match) : text;
};

/** "One. Two at roblox.com" becomes ["One", "Two at roblox.com"], also for Khmer sentences. */
export const splitSentences = (text) => text.split(/[។.]\s+/).filter(Boolean);
