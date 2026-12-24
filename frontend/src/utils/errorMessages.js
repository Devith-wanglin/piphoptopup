import km from '../locales/km';

/**
 * The server explains errors in English, so only its code is used. A code without a text gets the one of SERVER_ERROR.
 */
export const getErrorMessage = (error) => km.errors[error.code] ?? km.errors.SERVER_ERROR;
