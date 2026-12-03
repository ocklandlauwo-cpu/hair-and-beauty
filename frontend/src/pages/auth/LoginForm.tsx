import { useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { useForm } from 'react-hook-form'
import axios from 'axios'
import { z } from 'zod/v4'
import { zodResolver } from '@hookform/resolvers/zod'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { forgetSlug, rememberSlug } from '@/lib/brandedLogin'

const schema = z.object({
  login: z.string().trim().min(1, 'Email or phone number is required'),
  password: z.string().min(1, 'Password is required'),
})
type FormValues = z.infer<typeof schema>

/** The sign-in card. On a branded page `businessSlug` is sent so only that business's staff can sign in. */
export default function LoginForm({ businessSlug }: { businessSlug?: string }) {
  const { login } = useAuth()
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const inactive = params.get('reason') === 'inactive'
  const [serverError, setServerError] = useState<string | null>(null)

  const { register, handleSubmit, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
  })

  const onSubmit = async (values: FormValues) => {
    setServerError(null)
    try {
      const res = await authApi.login(businessSlug ? { ...values, business_slug: businessSlug } : values)
      const { token, user } = res.data.data
      login(token, user)
      // Sign-out returns to the page this user signed in on: their business's branded page,
      // else the general login (a shared device must not keep a previous user's business).
      if (businessSlug && user.role !== 'super_admin') rememberSlug(businessSlug)
      else forgetSlug()
      navigate(user.role === 'super_admin' ? '/platform/businesses' : '/', { replace: true })
    } catch (err) {
      let message = 'Invalid login or password.'
      if (axios.isAxiosError(err) && err.response?.status === 422) {
        const first = (err.response.data as { errors?: { login?: string[] } } | undefined)?.errors?.login?.[0]
        if (first) message = first
      }
      setServerError(message)
    }
  }

  return (
    <div className="rounded-2xl border border-warm-200 bg-white p-8 shadow-sm">
      <form onSubmit={handleSubmit(onSubmit)} className="space-y-5">
        <div className="space-y-1.5">
          <label htmlFor="login" className="block text-sm font-medium text-gray-700">
            Email or phone number
          </label>
          <input
            id="login"
            type="text"
            autoComplete="username"
            placeholder="you@example.com or 0754 000 000"
            className="block w-full rounded-lg border border-warm-200 px-3 h-10 text-sm placeholder:text-gray-400 focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 transition-colors"
            {...register('login')}
          />
          {errors.login && <p className="text-xs text-red-500">{errors.login.message}</p>}
        </div>

        <div className="space-y-1.5">
          <label htmlFor="password" className="block text-sm font-medium text-gray-700">
            Password
          </label>
          <input
            id="password"
            type="password"
            autoComplete="current-password"
            placeholder="••••••••"
            className="block w-full rounded-lg border border-warm-200 px-3 h-10 text-sm placeholder:text-gray-400 focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 transition-colors"
            {...register('password')}
          />
          {errors.password && <p className="text-xs text-red-500">{errors.password.message}</p>}
        </div>

        {inactive && !serverError && (
          <p role="alert" className="rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700">This business account is not active.</p>
        )}

        {serverError && (
          <p className="rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700">{serverError}</p>
        )}

        <button
          type="submit"
          disabled={isSubmitting}
          className="w-full rounded-xl bg-primary-600 px-4 h-11 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50 disabled:cursor-not-allowed transition-colors shadow-sm"
        >
          {isSubmitting ? 'Signing in…' : 'Sign in'}
        </button>
      </form>
    </div>
  )
}
