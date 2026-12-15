import { proxySuperAdmin } from '@/lib/super-admin-proxy';

export const dynamic = 'force-dynamic';

export async function GET(_req: Request, { params }: { params: { id: string } }) {
  return proxySuperAdmin(`/gyms/${encodeURIComponent(params.id)}/control-events`);
}
