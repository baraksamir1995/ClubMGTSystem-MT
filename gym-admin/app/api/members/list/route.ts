import { NextResponse } from 'next/server';

export const dynamic = 'force-dynamic';
import { resolveGymId, laravelApi } from '@/lib/api-gym-id';

export async function GET() {
  const resolved = await resolveGymId();
  if (resolved.response) return resolved.response;
  const { token } = resolved;

  // Slim picker list (no phone / DOB / gender) — the members list itself is
  // capped at 100 per page so it can't be used as a bulk export.
  const res = await laravelApi('/member-picker', token);
  const json = await res.json();
  if (!res.ok) return NextResponse.json({ error: json.error ?? 'Failed' }, { status: res.status });

  const rawMembers = json.data ?? json ?? [];
  const members = rawMembers.map((m: any) => ({
    id: m.id,
    member_number: String(m.member_number ?? ''),
    full_name: m.full_name ?? null,
    email: m.email ?? null,
    phone: null,
    photo_url: m.photo_url ?? null,
  }));

  return NextResponse.json({ members });
}
