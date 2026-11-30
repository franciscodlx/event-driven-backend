export interface StockLine {
  readonly sku: string;
  readonly quantity: number;
}

export class InsufficientStockError extends Error {
  override readonly name = 'InsufficientStockError';
}

/** Stock of one SKU. Invariant: available >= 0 and reserved >= 0. */
export class StockItem {
  constructor(
    readonly sku: string,
    private availableUnits: number,
    private reservedUnits: number,
  ) {}

  get available(): number {
    return this.availableUnits;
  }

  get reserved(): number {
    return this.reservedUnits;
  }

  canReserve(quantity: number): boolean {
    return quantity <= this.availableUnits;
  }

  reserve(quantity: number): void {
    if (!this.canReserve(quantity))
      throw new InsufficientStockError(`Only ${this.availableUnits} unit(s) of ${this.sku} left`);
    this.availableUnits -= quantity;
    this.reservedUnits += quantity;
  }

  release(quantity: number): void {
    const units = Math.min(quantity, this.reservedUnits);
    this.reservedUnits -= units;
    this.availableUnits += units;
  }
}

/** Sums quantities of repeated SKUs and sorts by SKU (deterministic lock order, no deadlocks). */
export function normalizeLines(lines: readonly StockLine[]): StockLine[] {
  const totals = new Map<string, number>();
  for (const { sku, quantity } of lines) totals.set(sku, (totals.get(sku) ?? 0) + quantity);
  return [...totals.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([sku, quantity]) => ({ sku, quantity }));
}

export type AllocationResult = { ok: true } | { ok: false; reason: string };

/**
 * All-or-nothing allocation: either every line is reserved or nothing changes.
 */
export function allocate(stock: readonly StockItem[], lines: readonly StockLine[]): AllocationResult {
  const bySku = new Map(stock.map((item) => [item.sku, item]));
  for (const line of lines) {
    const item = bySku.get(line.sku);
    if (!item) return { ok: false, reason: `unknown SKU ${line.sku}` };
    if (!item.canReserve(line.quantity)) return { ok: false, reason: `insufficient stock for ${line.sku}` };
  }
  for (const line of lines) bySku.get(line.sku)?.reserve(line.quantity);
  return { ok: true };
}
