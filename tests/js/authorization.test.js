import { describe, expect, it } from 'vitest';
import { buildAuthorization } from '@/hooks/use-authorization';

describe('authorization helpers', () => {
    const auth = buildAuthorization({
        context: 'school',
        isPlatformUser: false,
        roles: ['Accountant'],
        permissions: ['finance.view', 'finance.manage'],
        membership: { publicId: '01HX', status: 'active', joinedAt: null },
    });

    it('reports the permissions and roles the user has', () => {
        expect(auth.can('finance.view')).toBe(true);
        expect(auth.can('students.delete')).toBe(false);
        expect(auth.hasRole('Accountant')).toBe(true);
        expect(auth.hasRole('Proprietor')).toBe(false);
    });

    it('exposes the current membership and platform flag', () => {
        expect(auth.currentMembership?.status).toBe('active');
        expect(auth.isPlatformUser).toBe(false);
    });
});
