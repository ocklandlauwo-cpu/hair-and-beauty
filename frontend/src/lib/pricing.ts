import type { Service } from '@/api/services'

/**
 * Stationery bulk and customer prices, as the server applies them (App\Support\PriceBook):
 * the LOWEST of the normal price, the bulk tier the quantity reaches, and the client's price.
 */
export function bestServicePrice(service: Pick<Service, 'price' | 'tiers'>, units: number, customer?: number | null): { price: number; label: string | null } {
  let best: { price: number; label: string | null } = { price: Number(service.price), label: null }
  const tier = [...(service.tiers ?? [])].filter(t => t.min_quantity <= units).sort((a, b) => b.min_quantity - a.min_quantity)[0]
  if (tier && Number(tier.price) < best.price) best = { price: Number(tier.price), label: `bulk ${tier.min_quantity}+` }
  if (customer != null && customer < best.price) best = { price: customer, label: 'customer price' }
  return best
}
