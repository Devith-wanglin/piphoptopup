import kmAdmin from '../locales/kmAdmin';
import { formatUsd } from './format';

export const STOCK_STATUSES = ['OUT_OF_STOCK', 'LOW_STOCK', 'API_ERROR', 'UNKNOWN', 'IN_STOCK'];

export const getStockStatus = (status) => kmAdmin.stock.statuses[status] ?? status;

/** Why a check has this result. The pool needs no reason, because its number says enough. */
export const getStockReason = (reason) => (reason === 'shared_pool' ? null : (kmAdmin.stock.reasons[reason] ?? reason));

/** The price of a pool is for 1,000 Robux, because every package takes another amount. */
export const formatCost = (cost, isSharedPool) => {
  if (cost === null) {
    return null;
  }

  return isSharedPool ? kmAdmin.stock.poolCost(formatUsd(cost)) : formatUsd(cost);
};

export const formatRobux = (quantity) => `${quantity.toLocaleString('en-US')} Robux`;
