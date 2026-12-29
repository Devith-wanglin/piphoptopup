import { useEffect, useState } from 'react';
import { pollOrder } from '../api/orders';

// The API allows 60 requests per minute for each order and IP address, and AnajakPay wants one check in 3 seconds.
const POLL_INTERVAL_MS = 3_000;

const POLL_LIMIT_MS = 5 * 60 * 1000;

const isPaid = ({ status }) => status === 'paid' || status === 'processing';

// A late payment still moves an expired order to manual_review.
const canStillChange = (order) =>
  order.status === 'pending_payment' ||
  isPaid(order) ||
  (order.status === 'failed' && order.failure_reason === 'payment_expired');

/**
 * Keeps an order up to date. Polling stops when the order is settled, 5 minutes after its QR expired,
 * or 5 minutes after it was first seen as paid. `checkAgain` starts it again.
 */
export default function useOrderPolling(initialOrder) {
  const { public_token: publicToken, localExpiresAt } = initialOrder;
  const [order, setOrder] = useState(initialOrder);
  const [error, setError] = useState(null);
  const [isPolling, setIsPolling] = useState(true);
  const [round, setRound] = useState(1);

  useEffect(() => {
    const controller = new AbortController();
    let timer;
    let paidSeenAt = null;

    const poll = async () => {
      let isDone;
      let waitMs = POLL_INTERVAL_MS;

      try {
        const { data } = await pollOrder(publicToken, controller.signal);
        isDone = !canStillChange(data);
        paidSeenAt ??= isPaid(data) ? Date.now() : null;
        // Some answers only contain the status, so the details from earlier answers are kept.
        setOrder((previous) => ({ ...previous, ...data }));
        setError(null);
      } catch (pollError) {
        if (controller.signal.aborted) {
          return;
        }
        isDone = pollError.code === 'ORDER_NOT_FOUND';
        waitMs = Math.max(POLL_INTERVAL_MS, (pollError.retryAfterSeconds ?? 0) * 1000);
        setError(pollError);
      }

      if (isDone || Date.now() >= (paidSeenAt ?? localExpiresAt) + POLL_LIMIT_MS) {
        setIsPolling(false);
      } else {
        timer = setTimeout(poll, waitMs);
      }
    };

    poll();

    return () => {
      controller.abort();
      clearTimeout(timer);
    };
  }, [publicToken, localExpiresAt, round]);

  const checkAgain = () => {
    setIsPolling(true);
    setRound((previous) => previous + 1);
  };

  return { order, error, isPolling, checkAgain };
}
