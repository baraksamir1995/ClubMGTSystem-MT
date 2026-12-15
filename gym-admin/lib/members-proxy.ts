import { NextRequest, NextResponse } from 'next/server';
import { resolveGymId, laravelApi } from '@/lib/api-gym-id';

/**
 * Members-directory and memberships list proxies, shared by the normal list
 * routes (/api/members, /api/memberships) and their export twins
 * (/api/members/export, /api/memberships/export). The export twins call the
 * Laravel /exports/* endpoints, which add the super-admin "Allow Members
 * Export" gate on top of the same data and filters.
 *
 * Errors keep the backend `code` (GYM_SUSPENDED, MEMBERS_EXPORT_DISABLED) so
 * the client can react to it.
 */

function errorResponse(json: any, status: number) {
  return NextResponse.json(
    { error: json?.error ?? json?.message ?? 'Failed', ...(json?.code ? { code: json.code } : {}) },
    { status },
  );
}

export async function proxyMembersList(req: NextRequest, backendPath: '/members' | '/exports/members') {
  const resolved = await resolveGymId();
  if (resolved.response) return resolved.response;
  const { token } = resolved;

  const { searchParams } = new URL(req.url);
  const params = new URLSearchParams();
  if (searchParams.get('page')) params.set('page', searchParams.get('page')!);
  if (searchParams.get('limit')) params.set('per_page', searchParams.get('limit')!);
  if (searchParams.get('search')) params.set('search', searchParams.get('search')!);
  if (searchParams.get('status')) params.set('status', searchParams.get('status')!);
  if (searchParams.get('sort')) params.set('sort', searchParams.get('sort')!);

  const res = await laravelApi(`${backendPath}${params.toString() ? `?${params}` : ''}`, token);
  const json = await res.json().catch(() => null);
  if (!res.ok) return errorResponse(json, res.status);

  // Laravel paginate() returns { data, current_page, last_page, total, per_page }
  // Frontend expects { members, pagination: { page, pages, total, limit } }
  const members = (json?.data ?? []).map((m: any) => ({
    id: m.id,
    member_number: String(m.member_number ?? ''),
    status: m.status,
    joined_at: m.joined_at ?? m.created_at,
    notes: m.notes ?? null,
    plan_type: m.memberships?.[0]?.plan?.plan_type ?? null,
    plan_name: m.memberships?.[0]?.plan?.name ?? null,
    profile: m.user ? {
      id: m.user.id,
      full_name: m.user.full_name,
      email: m.user.email,
      phone: m.user.phone,
      photo_url: m.user.photo_url,
      email_verified: m.user.email_verified ?? false,
    } : {
      id: m.user_id ?? m.id,
      full_name: m.full_name ?? null,
      email: m.email ?? null,
      phone: m.phone ?? null,
      photo_url: m.photo_url ?? null,
      email_verified: m.email_verified ?? false,
    },
  }));

  return NextResponse.json({
    members,
    pagination: {
      page: json.current_page ?? 1,
      pages: json.last_page ?? 1,
      total: json.total ?? members.length,
      limit: json.per_page ?? 20,
    },
  });
}

// Fields forwarded to the Laravel /memberships endpoint. Anything outside
// this allow-list is dropped so request URLs stay tidy.
const MEMBERSHIP_FORWARD = [
  'page', 'limit', 'search', 'status', 'plan_type', 'source_type',
  'membership_kind',
  'start_from', 'start_to', 'end_from', 'end_to', 'expiring_days',
];

export async function proxyMembershipsList(req: NextRequest, backendPath: '/memberships' | '/exports/memberships') {
  const resolved = await resolveGymId();
  if (resolved.response) return resolved.response;
  const { token } = resolved;

  const { searchParams } = new URL(req.url);
  const params = new URLSearchParams();
  for (const key of MEMBERSHIP_FORWARD) {
    const v = searchParams.get(key);
    if (v) params.set(key, v);
  }

  const res = await laravelApi(`${backendPath}${params.toString() ? `?${params}` : ''}`, token);
  const json = await res.json().catch(() => null);
  if (!res.ok) return errorResponse(json, res.status);
  return NextResponse.json(json);
}
