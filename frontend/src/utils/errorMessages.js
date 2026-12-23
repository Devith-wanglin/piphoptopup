const MESSAGES = {
  VALIDATION_FAILED: 'Some details are not correct. Please check them and try again.',
  INVALID_PLAYER: 'We could not find this player. Please check the game and the ID.',
  LOOKUP_UNAVAILABLE: 'We cannot check players right now. Please try again in a few minutes.',
  GAME_NOT_FOUND: 'Top-up for this game is not available right now.',
  PACKAGE_NOT_FOUND: 'This package is no longer available. Please choose another one.',
  PAYMENT_UNAVAILABLE: 'Payment is not available right now. Nothing was charged. Please try again in a few minutes.',
  PIN_OUT_OF_STOCK: 'This gift card is out of stock. Please choose another one or try again later.',
  DELIVERY_UNAVAILABLE: 'We cannot deliver this package right now. Nothing was charged. Please try again later.',
  ORDER_NOT_FOUND: 'We could not find this order.',
  UNAUTHENTICATED: 'Wrong email or password.',
  FORBIDDEN: 'This account has no access to the admin panel.',
  RATE_LIMITED: 'Too many requests. Please wait a minute and try again.',
  NETWORK_ERROR: 'We cannot reach the server. Please check your internet connection.',
  SERVER_ERROR: 'Something went wrong on our side. Please try again.',
};

export const getErrorMessage = (error) => MESSAGES[error.code] ?? MESSAGES.SERVER_ERROR;
