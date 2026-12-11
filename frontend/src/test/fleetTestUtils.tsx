import type { ReactElement } from 'react'
import { render } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'

/** Renders a fleet page inside the providers, mounted at `pattern` and visited at `path`. */
export function renderFleet(ui: ReactElement, path = '/fleet', pattern = '/fleet') {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter initialEntries={[path]}>
          <Routes>
            <Route path={pattern} element={ui} />
          </Routes>
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>,
  )
}

export const axiosError = (status: number, data: unknown) => Object.assign(new Error('fail'), { isAxiosError: true, response: { status, data } })
