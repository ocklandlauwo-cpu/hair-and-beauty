import LoginForm from './LoginForm'

export default function LoginPage() {
  return (
    <div className="flex min-h-screen items-center justify-center bg-warm-50">
      <div className="w-full max-w-sm">
        {/* Logo mark */}
        <div className="mb-8 flex flex-col items-center gap-3">
          <div className="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-600 shadow-lg">
            <span className="text-lg font-extrabold text-white">BK</span>
          </div>
          <div className="text-center">
            <h1 className="text-2xl font-extrabold text-gray-900">Biashara Kidigit</h1>
            <p className="mt-1 text-sm text-gray-500">Biashara Yako, Mkononi Mwako</p>
          </div>
        </div>

        <LoginForm />
      </div>
    </div>
  )
}
