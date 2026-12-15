'use client';

import { useState, useEffect, useCallback } from 'react';
import { useParams } from 'next/navigation';
import Link from 'next/link';
import {
  ArrowLeft, Building2, Users, GitBranch, Dumbbell, FileText, Mail, Phone, User,
  ShieldAlert, ShieldCheck, Download, History, RefreshCw,
} from 'lucide-react';
import toast from 'react-hot-toast';
import { Badge, Button, Card, Field, Modal, Textarea } from '@/components/ui';
import { apiErrorMessage, networkErrorMessage, responseErrorMessage } from '@/lib/api-error';

interface GymDetail {
  id: string;
  name: string;
  city: string | null;
  country: string | null;
  logo_url: string | null;
  is_active: boolean;
  max_branches: number;
  members_count: number;
  branches_count: number;
  classes_count: number;
  membership_plans_count: number;
  created_at: string;
}

interface GymAdmin {
  id: string;
  full_name: string | null;
  email: string | null;
  phone: string | null;
}

interface AccessControls {
  operational_status: 'active' | 'suspended';
  suspended_at: string | null;
  suspension_reason: string | null;
  suspended_by: { id: string; full_name: string | null; email: string | null } | null;
  members_export_enabled: boolean;
}

interface ControlEvent {
  id: number;
  action: string;
  previous_value: string | null;
  new_value: string | null;
  actor_name: string | null;
  reason: string | null;
  created_at: string;
}

const ACTION_LABEL: Record<string, string> = {
  gym_suspended: 'Gym suspended',
  gym_reactivated: 'Gym reactivated',
  members_export_enabled: 'Members export enabled',
  members_export_disabled: 'Members export disabled',
};

const fmtDateTime = (iso: string | null) => {
  if (!iso) return '—';
  try {
    return new Date(iso).toLocaleString('en-GB', {
      day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
  } catch { return '—'; }
};

export default function SuperAdminGymDetailPage() {
  const { id } = useParams<{ id: string }>();
  const [gym, setGym] = useState<GymDetail | null>(null);
  const [admin, setAdmin] = useState<GymAdmin | null>(null);
  const [controls, setControls] = useState<AccessControls | null>(null);
  const [events, setEvents] = useState<ControlEvent[]>([]);
  const [loading, setLoading] = useState(true);
  const [notFound, setNotFound] = useState(false);

  const [suspendOpen, setSuspendOpen] = useState(false);
  const [reactivateOpen, setReactivateOpen] = useState(false);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);

  const loadEvents = useCallback(async () => {
    try {
      const res = await fetch(`/api/super-admin/gyms/${id}/control-events`);
      if (res.ok) setEvents((await res.json()).data ?? []);
    } catch { /* history is secondary — the controls still work */ }
  }, [id]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await fetch(`/api/super-admin/gyms/${id}`);
      if (res.status === 404) { setNotFound(true); return; }
      if (!res.ok) { toast.error(`Couldn't load gym — ${await responseErrorMessage(res)}`); return; }
      const json = await res.json();
      setGym(json.data);
      setAdmin(json.admin ?? null);
      setControls(json.access_controls);
    } catch { toast.error(networkErrorMessage()); }
    finally { setLoading(false); }
    loadEvents();
  }, [id, loadEvents]);

  useEffect(() => { load(); }, [load]);

  const suspended = controls?.operational_status === 'suspended';

  const submitSuspend = async () => {
    setBusy(true);
    try {
      const res = await fetch(`/api/super-admin/gyms/${id}/suspend`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ reason: reason.trim() || null }),
      });
      const json = await res.json().catch(() => null);
      if (!res.ok) { toast.error(`Couldn't suspend gym — ${apiErrorMessage(json, res.status)}`); return; }
      setControls(json.data);
      setSuspendOpen(false);
      setReason('');
      toast.success(`${gym?.name ?? 'Gym'} suspended`);
      loadEvents();
    } catch { toast.error(networkErrorMessage()); }
    finally { setBusy(false); }
  };

  const submitReactivate = async () => {
    setBusy(true);
    try {
      const res = await fetch(`/api/super-admin/gyms/${id}/reactivate`, { method: 'POST' });
      const json = await res.json().catch(() => null);
      if (!res.ok) { toast.error(`Couldn't reactivate gym — ${apiErrorMessage(json, res.status)}`); return; }
      setControls(json.data);
      setReactivateOpen(false);
      toast.success(`${gym?.name ?? 'Gym'} reactivated`);
      loadEvents();
    } catch { toast.error(networkErrorMessage()); }
    finally { setBusy(false); }
  };

  const toggleExport = async () => {
    if (!controls) return;
    const next = !controls.members_export_enabled;
    setExportBusy(true);
    try {
      const res = await fetch(`/api/super-admin/gyms/${id}/features`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ members_export_enabled: next }),
      });
      const json = await res.json().catch(() => null);
      if (!res.ok) { toast.error(`Couldn't update members export — ${apiErrorMessage(json, res.status)}`); return; }
      setControls(json.data);
      toast.success(`Members export ${next ? 'enabled' : 'disabled'}`);
      loadEvents();
    } catch { toast.error(networkErrorMessage()); }
    finally { setExportBusy(false); }
  };

  if (notFound) {
    return (
      <div className="space-y-4">
        <BackLink />
        <Card className="p-12 text-center">
          <p className="text-sm text-fg-muted">This gym no longer exists.</p>
        </Card>
      </div>
    );
  }

  if (loading && !gym) {
    return (
      <div className="space-y-4">
        <BackLink />
        <div className="h-40 bg-surface-2 border border-line rounded-xl animate-pulse" />
      </div>
    );
  }

  if (!gym || !controls) {
    return (
      <div className="space-y-4">
        <BackLink />
        <Card className="p-8 text-center space-y-3">
          <p className="text-sm text-fg-muted">Couldn&apos;t load this gym.</p>
          <Button variant="secondary" size="sm" onClick={load} leftIcon={<RefreshCw className="w-3.5 h-3.5" />}>Retry</Button>
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-5 max-w-4xl">
      <BackLink />

      {/* Header */}
      <div className="flex flex-wrap items-center gap-4">
        <div className="w-12 h-12 bg-brand/20 rounded-xl flex items-center justify-center flex-shrink-0 overflow-hidden">
          {gym.logo_url ? (
            // eslint-disable-next-line @next/next/no-img-element -- gym logo on external host
            <img src={gym.logo_url} alt={gym.name} className="w-full h-full object-cover" />
          ) : (
            <Building2 className="w-6 h-6 text-brand" aria-hidden />
          )}
        </div>
        <div className="min-w-0 flex-1">
          <h1 className="text-xl font-bold text-fg truncate">{gym.name}</h1>
          {(gym.city || gym.country) && (
            <p className="text-sm text-fg-muted">{[gym.city, gym.country].filter(Boolean).join(', ')}</p>
          )}
        </div>
        <div className="flex items-center gap-2">
          <Badge variant={suspended ? 'danger' : 'success'}>{suspended ? 'Suspended' : 'Operational'}</Badge>
          <Badge variant="neutral">{gym.is_active ? 'Listed' : 'Unlisted'}</Badge>
        </div>
      </div>

      {/* Overview */}
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <Stat icon={Users} label="Members" value={gym.members_count} />
        <Stat icon={GitBranch} label="Branches" value={`${gym.branches_count} / ${gym.max_branches}`} />
        <Stat icon={Dumbbell} label="Classes" value={gym.classes_count} />
        <Stat icon={FileText} label="Plans" value={gym.membership_plans_count} />
      </div>

      {admin && (
        <Card className="p-5">
          <h2 className="text-sm font-semibold text-fg mb-3">Gym owner</h2>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
            <p className="flex items-center gap-2 text-fg-muted min-w-0"><User className="w-4 h-4 text-fg-faint flex-shrink-0" aria-hidden /><span className="truncate">{admin.full_name ?? '—'}</span></p>
            <p className="flex items-center gap-2 text-fg-muted min-w-0"><Mail className="w-4 h-4 text-fg-faint flex-shrink-0" aria-hidden /><span className="truncate">{admin.email ?? '—'}</span></p>
            <p className="flex items-center gap-2 text-fg-muted min-w-0"><Phone className="w-4 h-4 text-fg-faint flex-shrink-0" aria-hidden /><span className="truncate">{admin.phone ?? '—'}</span></p>
          </div>
        </Card>
      )}

      {/* Access & Feature Controls */}
      <Card className="p-0 overflow-hidden">
        <div className="px-5 py-4 border-b border-line">
          <h2 className="text-base font-semibold text-fg">Access &amp; Feature Controls</h2>
          <p className="text-xs text-fg-muted mt-0.5">Managed by CLBY only. The gym&apos;s own administrators cannot see or change these settings.</p>
        </div>

        {/* Gym suspension */}
        <section className="px-5 py-5 border-b border-line space-y-4" aria-labelledby="suspension-heading">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="flex items-start gap-3">
              <div className={`w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0 ${suspended ? 'bg-danger-soft' : 'bg-success-soft'}`}>
                {suspended
                  ? <ShieldAlert className="w-5 h-5 text-danger" aria-hidden />
                  : <ShieldCheck className="w-5 h-5 text-success" aria-hidden />}
              </div>
              <div>
                <h3 id="suspension-heading" className="text-sm font-semibold text-fg">Gym Suspension</h3>
                <p className="text-xs text-fg-muted mt-0.5">
                  Operational status: <span className={`font-medium ${suspended ? 'text-danger' : 'text-success'}`}>{suspended ? 'Suspended' : 'Active'}</span>
                </p>
              </div>
            </div>
            {suspended ? (
              <Button variant="primary" size="sm" onClick={() => setReactivateOpen(true)}>Reactivate Gym</Button>
            ) : (
              <Button variant="danger" size="sm" onClick={() => setSuspendOpen(true)}>Suspend Gym</Button>
            )}
          </div>

          {suspended && (
            <dl className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm bg-danger-soft border border-line rounded-lg p-4">
              <div>
                <dt className="text-xs text-fg-faint">Suspended by</dt>
                <dd className="text-fg mt-0.5">{controls.suspended_by?.full_name ?? controls.suspended_by?.email ?? '—'}</dd>
              </div>
              <div>
                <dt className="text-xs text-fg-faint">Suspended on</dt>
                <dd className="text-fg mt-0.5">{fmtDateTime(controls.suspended_at)}</dd>
              </div>
              <div className="sm:col-span-3">
                <dt className="text-xs text-fg-faint">Reason (internal)</dt>
                <dd className="text-fg mt-0.5 whitespace-pre-wrap">{controls.suspension_reason || '—'}</dd>
              </div>
            </dl>
          )}
        </section>

        {/* Feature permissions */}
        <section className="px-5 py-5 space-y-3" aria-labelledby="features-heading">
          <h3 id="features-heading" className="text-xs font-semibold uppercase tracking-wide text-fg-faint">Feature Permissions</h3>
          <div className="flex items-start justify-between gap-4">
            <div className="flex items-start gap-3">
              <div className="w-9 h-9 rounded-lg bg-surface-3 flex items-center justify-center flex-shrink-0">
                <Download className="w-4 h-4 text-fg-muted" aria-hidden />
              </div>
              <div>
                <p id="members-export-label" className="text-sm font-semibold text-fg">Allow Members Export</p>
                <p id="members-export-desc" className="text-xs text-fg-muted mt-0.5 max-w-lg">
                  Controls whether this gym&apos;s administrators can export members&apos; data from the Gym Admin Dashboard.
                </p>
                {suspended && (
                  <p className="text-xs text-warning mt-1">The gym is suspended, so nothing can be exported until it is reactivated. This setting is kept as is.</p>
                )}
              </div>
            </div>
            <button
              type="button"
              role="switch"
              aria-checked={controls.members_export_enabled}
              aria-labelledby="members-export-label"
              aria-describedby="members-export-desc"
              disabled={exportBusy}
              onClick={toggleExport}
              className={`relative inline-flex h-5 w-9 flex-shrink-0 items-center rounded-full transition-colors disabled:opacity-50 ${controls.members_export_enabled ? 'bg-success' : 'bg-surface-4'}`}
            >
              <span className={`inline-block h-3.5 w-3.5 rounded-full bg-surface-2 shadow transition-transform ${controls.members_export_enabled ? 'translate-x-4' : 'translate-x-0.5'}`} />
            </button>
          </div>
        </section>
      </Card>

      {/* Audit history */}
      <Card className="p-5">
        <div className="flex items-center gap-2 mb-3">
          <History className="w-4 h-4 text-fg-faint" aria-hidden />
          <h2 className="text-sm font-semibold text-fg">Control history</h2>
        </div>
        {events.length === 0 ? (
          <p className="text-sm text-fg-faint">No access or feature changes yet.</p>
        ) : (
          <ol className="divide-y divide-line">
            {events.map(ev => (
              <li key={ev.id} className="py-3 flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="text-sm text-fg">
                    {ACTION_LABEL[ev.action] ?? ev.action}
                    {ev.previous_value && ev.new_value && (
                      <span className="text-fg-faint"> · {ev.previous_value} → {ev.new_value}</span>
                    )}
                  </p>
                  {ev.reason && <p className="text-xs text-fg-muted mt-0.5 whitespace-pre-wrap">Reason: {ev.reason}</p>}
                </div>
                <p className="text-xs text-fg-faint text-end">
                  {ev.actor_name ?? 'Unknown'}<br />{fmtDateTime(ev.created_at)}
                </p>
              </li>
            ))}
          </ol>
        )}
      </Card>

      {/* Suspend confirmation */}
      <Modal open={suspendOpen} onClose={() => !busy && setSuspendOpen(false)} size="md">
        <Modal.Header>Suspend {gym.name}?</Modal.Header>
        <Modal.Body className="space-y-4">
          <p className="text-sm text-fg-muted">
            Suspending this gym will prevent its administrators, staff, coaches, and members from using its dashboard and mobile application services until the gym is reactivated.
          </p>
          <p className="text-xs text-fg-faint">
            No data is deleted and no subscriptions, bookings or payments are changed. Payment callbacks and scheduled jobs keep running.
          </p>
          <Field label="Suspension reason (internal, optional)">
            <Textarea
              value={reason}
              onChange={e => setReason(e.target.value)}
              maxLength={1000}
              rows={3}
              placeholder="e.g. Unpaid subscription invoice"
            />
          </Field>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="ghost" onClick={() => setSuspendOpen(false)} disabled={busy}>Cancel</Button>
          <Button variant="danger" onClick={submitSuspend} isLoading={busy}>Suspend Gym</Button>
        </Modal.Footer>
      </Modal>

      {/* Reactivate confirmation */}
      <Modal open={reactivateOpen} onClose={() => !busy && setReactivateOpen(false)} size="sm">
        <Modal.Header>Reactivate {gym.name}?</Modal.Header>
        <Modal.Body>
          <p className="text-sm text-fg-muted">
            Access to the dashboard and the mobile app is restored for this gym&apos;s users, according to their existing permissions. Feature permissions stay as they are.
          </p>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="ghost" onClick={() => setReactivateOpen(false)} disabled={busy}>Cancel</Button>
          <Button variant="primary" onClick={submitReactivate} isLoading={busy}>Reactivate Gym</Button>
        </Modal.Footer>
      </Modal>
    </div>
  );
}

function BackLink() {
  return (
    <Link href="/super-admin" className="inline-flex items-center gap-1.5 text-sm text-fg-muted hover:text-fg">
      <ArrowLeft className="w-4 h-4" aria-hidden /> All gyms
    </Link>
  );
}

function Stat({ icon: Icon, label, value }: { icon: typeof Users; label: string; value: number | string }) {
  return (
    <Card className="p-4">
      <div className="flex items-center gap-2 text-fg-faint">
        <Icon className="w-3.5 h-3.5" aria-hidden />
        <span className="text-xs">{label}</span>
      </div>
      <p className="text-lg font-semibold text-fg mt-1">{value}</p>
    </Card>
  );
}
