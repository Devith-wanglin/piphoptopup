const NAMES = { topix: 'Topix', limblox: 'LimbLox' };

export const SUPPLIER_OPTIONS = Object.entries(NAMES);

export const getSupplierName = (code) => NAMES[code] ?? code;
