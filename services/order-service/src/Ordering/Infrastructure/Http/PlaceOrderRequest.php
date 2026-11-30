<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Http;

use Illuminate\Foundation\Http\FormRequest;
use Ordering\Application\PlaceOrder\PlaceOrder;

final class PlaceOrderRequest extends FormRequest
{
    public const string IDEMPOTENCY_HEADER = 'Idempotency-Key';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:255'],
            'customerId' => ['required', 'string', 'max:100'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.sku' => ['required', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'items.*.unitPriceCents' => ['required', 'integer', 'min:0', 'max:100000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['idempotency_key.required' => 'The Idempotency-Key header is required.'];
    }

    public function toCommand(): PlaceOrder
    {
        /** @var list<array{sku: string, quantity: int|string, unitPriceCents: int|string}> $items */
        $items = $this->validated('items');

        return new PlaceOrder(
            idempotencyKey: (string) $this->validated('idempotency_key'),
            customerId: (string) $this->validated('customerId'),
            currency: (string) $this->validated('currency'),
            items: array_values(array_map(static fn (array $i) => [
                'sku' => (string) $i['sku'],
                'quantity' => (int) $i['quantity'],
                'unitPriceCents' => (int) $i['unitPriceCents'],
            ], $items)),
        );
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header(self::IDEMPOTENCY_HEADER)]);
    }
}
