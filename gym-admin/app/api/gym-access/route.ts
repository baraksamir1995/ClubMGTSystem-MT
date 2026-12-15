import { NextResponse } from 'next/server';
import { cookies } from 'next/headers';

export const dynamic = 'force-dynamic';

const BACKEND_URL = process.env.BACKEND_URL || 'http://localhost:8080';

/**
 * Live gym access state for the signed-in user ({ status, members_export_enabled }),
 * polled by <GymAccessWatcher />. Reads /me directly (not the 5s meCache in
 * api-gym-id) so a suspension or reactivation shows up on the next poll.
 * /me stays reachable while a gym is suspended, unlike gym-scoped routes.
 */
export async function GET() {
  const cookieStore = await cookies();
  const raw = cookieStore.get('auth_token')?.value ?? '';
  const token = raw.includes('%') ? decodeURIComponent(raw) : raw;
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 });

  try {
    const res = await fetch(`${BACKEND_URL}/api/me`, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
      cache: 'no-store',
    });
    if (!res.ok) return NextResponse.json({ error: 'Failed' }, { status: res.status });
    const me = await res.json();
    return NextResponse.json({
      status: me?.gym_access?.status ?? 'active',
      members_export_enabled: me?.gym_access?.members_export_enabled ?? true,
    });
  } catch {
    return NextResponse.json({ error: 'Service unavailable' }, { status: 503 });
  }
}
