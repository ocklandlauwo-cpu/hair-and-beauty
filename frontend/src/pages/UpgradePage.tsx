import { Lock } from 'lucide-react'

interface UpgradePageProps {
  /** The lock text, e.g. "Available on Professional plan — contact Biashara Kidigit". */
  message: string
  title?: string
}

/** Shown in place of a screen the business's plan or modules do not include. */
export default function UpgradePage({ message, title = 'Not on your plan' }: UpgradePageProps) {
  return (
    <div className="mx-auto flex max-w-md flex-col items-center gap-3 rounded-2xl border border-warm-200 bg-white px-6 py-12 text-center">
      <div className="flex h-12 w-12 items-center justify-center rounded-full bg-primary-50">
        <Lock size={20} className="text-primary-600" aria-hidden="true" />
      </div>
      <h1 className="text-lg font-semibold text-gray-900">{title}</h1>
      <p className="text-sm text-gray-600" data-testid="upgrade-message">{message}</p>
    </div>
  )
}
