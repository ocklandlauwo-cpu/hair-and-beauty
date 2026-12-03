import { Link, useParams, useSearchParams } from 'react-router-dom'
import axios from 'axios'
import { useQuery } from '@tanstack/react-query'
import { authApi } from '@/api/auth'
import { GENERAL_LOGIN_PATH } from '@/lib/brandedLogin'
import LoginForm from './LoginForm'

/** A business's own sign-in page: its logo and name, "powered by Biashara Kidigit", and a login tied to it. */
export default function BrandedLoginPage() {
  const { slug = '' } = useParams<{ slug: string }>()
  const inactive = useSearchParams()[0].get('reason') === 'inactive'
  const { data: business, isLoading, isError, error, refetch, isFetching } = useQuery({
    queryKey: ['public-business', slug],
    queryFn: () => authApi.publicBusiness(slug).then((r) => r.data.data),
    retry: false,
    staleTime: 5 * 60_000,
  })

  // Only a 404 means the business is unknown or not open; anything else (e.g. 429) may pass.
  const notFound = isError && axios.isAxiosError(error) && error.response?.status === 404

  return (
    <div className="flex min-h-screen items-center justify-center bg-warm-50">
      <div className="w-full max-w-sm px-4 sm:px-0">
        {isLoading && <p className="text-center text-sm text-gray-400">Loading…</p>}

        {!isLoading && (isError || !business) && !notFound && (
          <div className="rounded-2xl border border-warm-200 bg-white p-8 text-center shadow-sm">
            <h1 className="text-lg font-bold text-gray-900">Couldn't load this business's login page</h1>
            <p className="mt-2 text-sm text-gray-500">Please try again in a moment.</p>
            <button type="button" onClick={() => void refetch()} disabled={isFetching}
              className="mt-4 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">
              Try again
            </button>
          </div>
        )}

        {!isLoading && notFound && (
          <div className="rounded-2xl border border-warm-200 bg-white p-8 text-center shadow-sm">
            {inactive ? (
              <h1 role="alert" className="text-lg font-bold text-gray-900">This business account is not active.</h1>
            ) : (
              <>
                <h1 className="text-lg font-bold text-gray-900">Business not found</h1>
                <p className="mt-2 text-sm text-gray-500">Check the link you were given, or use the general sign-in page.</p>
              </>
            )}
            <Link to={GENERAL_LOGIN_PATH} className="mt-4 inline-block text-sm font-semibold text-primary-600 hover:underline">
              Go to the sign-in page
            </Link>
          </div>
        )}

        {business && (
          <>
            <div className="mb-8 flex flex-col items-center gap-3">
              {business.logo_url ? (
                <img src={business.logo_url} alt={`${business.name} logo`} className="h-16 w-16 rounded-2xl object-contain" />
              ) : (
                <div className="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-600 shadow-lg">
                  <span className="text-lg font-extrabold text-white">{business.name.charAt(0).toUpperCase()}</span>
                </div>
              )}
              <div className="text-center">
                <h1 className="text-2xl font-extrabold text-gray-900">{business.name}</h1>
                <p className="mt-1 text-xs text-gray-500">powered by Biashara Kidigit</p>
              </div>
            </div>
            <LoginForm businessSlug={slug} />
          </>
        )}
      </div>
    </div>
  )
}
