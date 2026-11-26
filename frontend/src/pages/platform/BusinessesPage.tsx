import { useQuery } from '@tanstack/react-query'
import { platformApi, type PlatformBusiness } from '@/api/platform'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'

export default function BusinessesPage() {
  const { data, isLoading } = useQuery({
    queryKey: ['platform', 'businesses'],
    queryFn: () => platformApi.businesses().then((r) => r.data.data),
  })

  return (
    <div className="space-y-4">
      <h1 className="text-xl font-bold text-gray-900">Businesses</h1>
      <div className="rounded-2xl border border-warm-200 bg-white">
        <DataTable<PlatformBusiness>
          isLoading={isLoading}
          data={data ?? []}
          emptyMessage="No businesses found."
          columns={[
            { key: 'name', header: 'Name' },
            { key: 'industry', header: 'Industry' },
            { key: 'users_count', header: 'Users' },
            {
              key: 'is_active',
              header: 'Status',
              render: (b) => (
                <Badge variant={b.is_active ? 'success' : 'danger'}>
                  {b.is_active ? 'Active' : 'Inactive'}
                </Badge>
              ),
            },
          ]}
        />
      </div>
    </div>
  )
}
