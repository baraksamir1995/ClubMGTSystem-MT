import { NextRequest } from 'next/server';
import { proxyMembersList } from '@/lib/members-proxy';

export const dynamic = 'force-dynamic';

// Members export data source: same shape as GET /api/members, gated by the
// gym's "Allow Members Export" setting on the backend.
export async function GET(req: NextRequest) {
  return proxyMembersList(req, '/exports/members');
}
