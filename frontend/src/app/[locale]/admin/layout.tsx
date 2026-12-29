import ProtectedRoute from '@/components/auth/ProtectedRoute';
import AdminSidebar from '@/components/admin/AdminSidebar';
import AdminTwoFactorGate from '@/components/admin/AdminTwoFactorGate';

export default function AdminLayout({ children }: { children: React.ReactNode }) {
  return (
    <ProtectedRoute adminOnly>
      <div className="min-h-screen bg-sand flex flex-col md:flex-row">
        <AdminSidebar />
        <main className="flex-1 p-6 lg:p-8 overflow-x-hidden">
          <AdminTwoFactorGate>{children}</AdminTwoFactorGate>
        </main>
      </div>
    </ProtectedRoute>
  );
}