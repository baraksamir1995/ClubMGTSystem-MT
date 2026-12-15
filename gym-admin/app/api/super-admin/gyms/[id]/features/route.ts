import { NextRequest } from 'next/server';
import { proxySuperAdmin } from '@/lib/super-admin-proxy';

export const dynamic = 'force-dynamic';

export async function PATCH(req: NextRequest, { params }: { params: { id: string } }) {
  const body = await req.json().catch(() => ({}));
  return proxySuperAdmin(`/gyms/${encodeURIComponent(params.id)}/features`, { method: 'PATCH', body });
}
