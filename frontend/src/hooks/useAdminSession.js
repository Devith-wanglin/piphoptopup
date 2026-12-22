import { useSyncExternalStore } from 'react';
import { getAdminSession, subscribeToAdminSession } from '../utils/adminSession';

/**
 * The logged-in admin, or null. Components update when the session starts or ends.
 */
export default function useAdminSession() {
  return useSyncExternalStore(subscribeToAdminSession, getAdminSession);
}
