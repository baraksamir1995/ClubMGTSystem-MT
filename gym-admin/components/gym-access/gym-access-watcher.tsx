'use client';

import { useEffect, useRef } from 'react';
import { useRouter } from 'next/navigation';

const POLL_MS = 60_000;

/**
 * Keeps an open dashboard in step with the super-admin access controls
 * without a reload: when the gym's live status differs from what the page
 * was rendered with, it refreshes the route so the dashboard layout swaps
 * to (or away from) the suspension screen and the export actions follow
 * the current switch.
 *
 * Checks on an interval, when the tab regains focus, and right after any
 * dashboard API call answers 403 (how a suspension first surfaces mid-
 * session). The fetch hook only watches statuses; it never changes requests
 * or responses.
 */
export default function GymAccessWatcher({
  status,
  membersExportEnabled,
}: {
  status: 'active' | 'suspended';
  membersExportEnabled: boolean;
}) {
  const router = useRouter();
  const inFlight = useRef(false);
  const rendered = useRef({ status, membersExportEnabled });
  rendered.current = { status, membersExportEnabled };

  useEffect(() => {
    const check = async () => {
      if (inFlight.current) return;
      inFlight.current = true;
      try {
        const res = await originalFetch('/api/gym-access', { cache: 'no-store' });
        if (!res.ok) return;
        const live = await res.json();
        if (live.status !== rendered.current.status
          || live.members_export_enabled !== rendered.current.membersExportEnabled) {
          router.refresh();
        }
      } catch {
        // Offline / transient — the next tick retries.
      } finally {
        inFlight.current = false;
      }
    };

    const originalFetch = window.fetch.bind(window);
    const patched: typeof window.fetch = async (...args) => {
      const res = await originalFetch(...args);
      if (res.status === 403) {
        const url = typeof args[0] === 'string' ? args[0] : args[0] instanceof URL ? args[0].href : args[0].url;
        if (url.includes('/api/') && !url.includes('/api/gym-access')) void check();
      }
      return res;
    };
    window.fetch = patched;

    const onVisible = () => { if (document.visibilityState === 'visible') void check(); };
    const timer = window.setInterval(check, POLL_MS);
    window.addEventListener('focus', onVisible);
    document.addEventListener('visibilitychange', onVisible);

    return () => {
      if (window.fetch === patched) window.fetch = originalFetch;
      window.clearInterval(timer);
      window.removeEventListener('focus', onVisible);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [router]);

  return null;
}
