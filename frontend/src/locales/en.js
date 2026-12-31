/**
 * The short English line under the Khmer title of each stage of an order. All other texts are only in Khmer (km.js).
 */
const en = {
  waiting: 'Waiting for Bakong scan...',
  waitingForAba: 'Waiting for ABA scan...',
  sending: (packageName) =>
    `Payment confirmed! Sending ${packageName} to your account (about 30 seconds to 2 minutes)...`,
  // Robux by Group Payout or by Gamepass, which take longer.
  sendingSlowly: (packageName) => `Payment confirmed! Sending ${packageName}...`,
  preparingCode: 'Payment confirmed! Preparing your gift card code (about 30 seconds to 2 minutes)...',
  delivered: 'Delivered!',
};

export default en;
