import { cookies } from 'next/headers';
import { redirect } from 'next/navigation';
import MembersTable from '@/components/members/members-table';
import MembershipsTable from '@/components/members/memberships-table';
import MembersModuleTabs from '@/components/members/members-module-tabs';

export const dynamic = 'force-dynamic';

const BACKEND_URL = process.env.BACKEND_URL || 'http://localhost:8080';

async function fetchApi(path: string, token: string) {
  try {
    const res = await fetch(`${BACKEND_URL}/api${path}`, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
      cache: 'no-store',
    });
    if (!res.ok) return null;
    return res.json();
  } catch {
    return null;
  }
}

export interface MemberWithProfile {
  id: string;
  member_number: string;
  status: string;
  joined_at: string;
  notes: string | null;
  plan_type: string | null;
  plan_name: string | null;
  profile: {
    id: string;
    full_name: string | null;
    email: string | null;
    phone: string | null;
    photo_url: string | null;
    email_verified?: boolean;
  } | null;
}

interface PageProps {
  searchParams: Promise<{ view?: string }>;
}

export default async function MembersPage({ searchParams }: PageProps) {
  const cookieStore = await cookies();
  const token = decodeURIComponent(cookieStore.get('auth_token')?.value ?? '');
  if (!token) redirect('/login');

  const sp = await searchParams;
  const view = sp.view === 'memberships' ? 'memberships' : 'members';

  const { getStaffPermissions, getMe } = await import('@/lib/get-permissions');
  const permissions = await getStaffPermissions(token);
  // CLBY-level switch, read live from /me on every render. Hides the export
  // actions; the backend /exports/* endpoints enforce it independently.
  const me = await getMe(token);
  const membersExportEnabled = me?.gym_access?.members_export_enabled !== false;

  // Memberships sub-tab fetches its own data client-side; the directory
  // tab still SSRs the first page so the initial paint is fast.
  if (view === 'memberships') {
    return (
      <div className="space-y-5">
        <MembersModuleTabs />
        <MembershipsTable membersExportEnabled={membersExportEnabled} />
      </div>
    );
  }

  const membersData = await fetchApi('/members?page=1&limit=20', token);

  const members: MemberWithProfile[] = (membersData?.data ?? []).map((m: any) => ({
    id: m.id,
    member_number: String(m.member_number ?? ''),
    status: m.status,
    joined_at: m.joined_at,
    notes: m.notes ?? null,
    plan_type: m.plan_type ?? null,
    plan_name: m.plan_name ?? null,
    profile: m.user ? {
      id: m.user.id,
      full_name: m.user.full_name,
      email: m.user.email,
      phone: m.user.phone,
      photo_url: m.user.photo_url,
    } : {
      id: m.user_id ?? m.id,
      full_name: m.full_name ?? null,
      email: m.email ?? null,
      phone: m.phone ?? null,
      photo_url: m.photo_url ?? null,
    },
  }));

  const pagination = membersData?.pagination ?? membersData?.meta ?? { page: 1, limit: 20, total: members.length, pages: 1 };

  return (
    <div className="space-y-5">
      <MembersModuleTabs />
      <MembersTable members={members} initialPagination={pagination} permissions={permissions} membersExportEnabled={membersExportEnabled} />
    </div>
  );
}
