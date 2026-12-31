const NAMES = { topix: 'Topix', limblox: 'LimbLox', gamecore: 'GameCore' };

export const SUPPLIER_OPTIONS = Object.entries(NAMES);

export const getSupplierName = (code) => NAMES[code] ?? code;
