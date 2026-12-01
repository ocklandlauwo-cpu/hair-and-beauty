import { clsx, type ClassValue } from 'clsx'
import { twMerge } from 'tailwind-merge'

export function cn(...inputs: ClassValue[]): string {
  return twMerge(clsx(inputs))
}

/** The server message of a failed API call (e.g. a plan_limit_reached 422), or the fallback. */
export function apiErrorMessage(err: unknown, fallback: string): string {
  const message = (err as { response?: { data?: { message?: unknown } } })?.response?.data?.message
  if (typeof message === 'string' && message !== '') return message
  return err instanceof Error && err.message ? err.message : fallback
}
