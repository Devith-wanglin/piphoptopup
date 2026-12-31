import { useRef, useState } from 'react';
import { createOrder } from '../api/orders';

/** 32 random hex digits. Not crypto.randomUUID(), which browsers only have on https and localhost. */
const createIdempotencyKey = () =>
  Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');

/**
 * Creates an order and gives it to `onCreated`, together with its `request`, so that an expired order can be made again.
 * `create` returns the error, or nothing when it worked.
 */
export default function useCreateOrder(onCreated) {
  const [error, setError] = useState(null);
  const [isCreating, setIsCreating] = useState(false);
  // What the customer tried to order last, and its key. When the answer got lost, the next try with the same key gets the
  // order that already exists.
  const lastTry = useRef(null);

  const create = async (request) => {
    setError(null);
    setIsCreating(true);
    const purchase = JSON.stringify(request);
    if (lastTry.current?.purchase !== purchase) {
      lastTry.current = { purchase, key: createIdempotencyKey() };
    }
    try {
      onCreated({ ...(await createOrder(request, lastTry.current.key)), request });

      return undefined;
    } catch (createError) {
      setError(createError);
      setIsCreating(false);
      if (createError.code === 'IDEMPOTENCY_KEY_REUSED') {
        lastTry.current = null;
      }

      return createError;
    }
  };

  return { create, error, isCreating, clearError: () => setError(null) };
}
