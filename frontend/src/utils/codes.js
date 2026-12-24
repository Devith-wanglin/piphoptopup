import kmAdmin from '../locales/kmAdmin';

/**
 * The Khmer text for a status, a reason or a delivery method. A code without one, such as "new_status", becomes
 * "New status".
 */
export const formatCode = (code) =>
  kmAdmin.codes[code] ?? code.charAt(0).toUpperCase() + code.slice(1).replaceAll('_', ' ');
