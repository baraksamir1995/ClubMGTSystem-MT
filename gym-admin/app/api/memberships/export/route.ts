import { NextRequest } from 'next/server';
import { proxyMembershipsList } from '@/lib/members-proxy';

export const dynamic = 'force-dynamic';

// Memberships export data source: same shape as GET /api/memberships, gated
// by the gym's "Allow Members Export" setting on the backend.
export async function GET(req: NextRequest) {
  return proxyMembershipsList(req, '/exports/memberships');
}
