import { getTranslations } from 'next-intl/server';
import { ShieldAlert } from 'lucide-react';
import SignOutButton from '@/components/sign-out-button';
import GymAccessWatcher from './gym-access-watcher';

/**
 * Rendered by the dashboard layout INSTEAD of the dashboard whenever the
 * signed-in user's gym is suspended, so no page, nav or action of the gym is
 * reachable — including by typing a URL, since every /dashboard route goes
 * through that layout. Not a modal over live content: there is nothing
 * underneath to dismiss it to. The backend rejects the gym's API calls
 * independently (GYM_SUSPENDED).
 *
 * The internal suspension reason is never shown here. Users can only sign
 * out; the watcher swaps the dashboard back in once the gym is reactivated.
 */
export default async function GymSuspendedScreen({ membersExportEnabled }: { membersExportEnabled: boolean }) {
  const t = await getTranslations('layout.suspended');

  return (
    <div className="min-h-screen bg-surface flex items-center justify-center p-6">
      <GymAccessWatcher status="suspended" membersExportEnabled={membersExportEnabled} />
      <div
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="gym-suspended-title"
        aria-describedby="gym-suspended-message"
        className="w-full max-w-md bg-surface-2 border border-line rounded-2xl p-8 text-center shadow-lg"
      >
        <div className="w-14 h-14 mx-auto mb-5 rounded-2xl bg-danger-soft flex items-center justify-center">
          <ShieldAlert className="w-7 h-7 text-danger" aria-hidden />
        </div>
        <h1 id="gym-suspended-title" className="text-xl font-semibold text-fg">{t('title')}</h1>
        <p id="gym-suspended-message" className="text-sm text-fg-muted mt-3 leading-relaxed">{t('message')}</p>
        <div className="mt-6 pt-4 border-t border-line" role="menu">
          <SignOutButton />
        </div>
      </div>
    </div>
  );
}
