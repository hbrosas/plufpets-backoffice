<?php

namespace App\Actions;

use App\Enums\CatalogItemType;
use App\Enums\CommissionRole;
use App\Enums\ShopOrderStatus;
use App\Enums\TaxFeeType;
use App\Models\BranchInventory;
use App\Models\CatalogItem;
use App\Models\CatalogItemModifierOptionPrice;
use App\Models\CatalogItemVariant;
use App\Models\DeliveryMethod;
use App\Models\DeliverySchedule;
use App\Models\Employee;
use App\Models\EmployeeServiceCommission;
use App\Models\HotelStay;
use App\Models\Modifier;
use App\Models\PaymentMethod;
use App\Models\PosOpenOrder;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSaleItemCommission;
use App\Models\PosSalePayment;
use App\Models\PosSaleTax;
use App\Models\PosShift;
use App\Models\TaxFee;
use App\Support\Peso;
use App\Support\TestingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordPosSale
{
    public function __construct(
        private CalculateServiceCommission $calculateServiceCommission,
        private ShopOrderStock $shopOrderStock,
    ) {}

    /**
     * @param  array{employee_number: string, name: string}  $employee
     * @param  array{
     *     items: list<array{catalog_item_variant_id: int, quantity: int, notes?: string|null, modifiers?: list<array{modifier_id: int, option: string}>}>,
     *     payments: list<array{payment_method_id: int, amount: mixed, amount_tendered?: mixed, reference_number?: string|null}>,
     *     delivery_method_id?: int|null,
     *     delivery_fee?: mixed
     * }  $attributes
     */
    public function handle(PosShift $shift, array $attributes, array $employee, ?PosOpenOrder $shopOrder = null): PosSale
    {
        return DB::transaction(function () use ($shift, $attributes, $employee, $shopOrder): PosSale {
            $shift = PosShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => 'Open a shift before recording a sale.',
                ]);
            }

            $shopOrder = $this->lockedShopOrder($shopOrder);
            $prepared = $this->prepare($shift, $attributes, true, $this->shopOrderStock->coveredQuantities($shopOrder));
            $deliveryMethod = $prepared['delivery_method'];
            $deliverySchedule = $prepared['delivery_schedule'];
            $preparedItems = $prepared['items'];
            $taxRows = $prepared['tax_rows'];
            $preparedPayments = $prepared['payments'];
            $primaryPayment = $prepared['primary_payment'];
            $preferredOn = $prepared['preferred_on'];

            $sale = PosSale::query()->create([
                'pos_shift_id' => $shift->id,
                'branch_id' => $shift->branch_id,
                'hotel_stay_id' => $attributes['hotel_stay_id'] ?? null,
                'number' => $this->assignedNumber($shift->branch_id, $attributes['number'] ?? null),
                'payment_method_id' => $primaryPayment['payment_method_id'],
                'payment_method_name' => $prepared['payment_method_name'],
                'is_cash' => $prepared['has_cash'],
                'delivery_method_id' => $deliveryMethod?->id,
                'delivery_method_name' => $deliveryMethod?->name,
                'delivery_fee' => number_format($prepared['delivery_fee'], 2, '.', ''),
                'delivery_schedule_id' => $deliverySchedule?->id,
                'preferred_on' => $preferredOn,
                'subtotal' => number_format($prepared['subtotal'], 2, '.', ''),
                'tax_total' => number_format($prepared['tax_total'], 2, '.', ''),
                'total' => number_format($prepared['total'], 2, '.', ''),
                'hotel_credit' => number_format($prepared['hotel_credit'], 2, '.', ''),
                'amount_tendered' => number_format($prepared['amount_tendered'], 2, '.', ''),
                'change_due' => number_format($prepared['change_due'], 2, '.', ''),
                'sold_by_employee_number' => $employee['employee_number'],
                'sold_by_name' => $employee['name'],
                'sold_at' => now(),
            ]);

            $this->storeSaleItems($sale, $preparedItems);
            $this->decrementInventories($shift->branch_id, $preparedItems);

            foreach ($preparedPayments as $preparedPayment) {
                if ($preparedPayment['payment_method_id'] === null) {
                    continue;
                }

                PosSalePayment::query()->create([
                    'pos_sale_id' => $sale->id,
                    'payment_method_id' => $preparedPayment['payment_method_id'],
                    'payment_method_name' => $preparedPayment['payment_method_name'],
                    'is_cash' => $preparedPayment['is_cash'],
                    'amount' => $preparedPayment['amount'],
                    'amount_tendered' => $preparedPayment['amount_tendered'],
                    'change_due' => $preparedPayment['change_due'],
                    'reference_number' => $preparedPayment['reference_number'],
                ]);
            }

            foreach ($taxRows as $taxRow) {
                PosSaleTax::query()->create([
                    'pos_sale_id' => $sale->id,
                    'tax_fee_id' => $taxRow['tax_fee']->id,
                    'name' => $taxRow['tax_fee']->name,
                    'type' => $taxRow['tax_fee']->type,
                    'rate' => $taxRow['tax_fee']->rate,
                    'amount' => $taxRow['amount'],
                ]);
            }

            if ($shopOrder instanceof PosOpenOrder) {
                if ($deliverySchedule instanceof DeliverySchedule) {
                    $shopOrder->delivery_schedule_id = $deliverySchedule->id;
                    $shopOrder->preferred_on = $preferredOn;
                    $shopOrder->save();
                }

                $this->shopOrderStock->commit($shopOrder);
            }

            return $sale;
        });
    }

    private function lockedShopOrder(?PosOpenOrder $shopOrder): ?PosOpenOrder
    {
        if (! $shopOrder instanceof PosOpenOrder) {
            return null;
        }

        $locked = PosOpenOrder::query()->whereKey($shopOrder->id)->lockForUpdate()->first();

        if (! $locked instanceof PosOpenOrder) {
            return null;
        }

        $canCharge = in_array($locked->status, [ShopOrderStatus::Placed->value, ShopOrderStatus::Preparing->value], true);

        if (is_string($locked->status) && $locked->status !== '' && ! $canCharge) {
            throw ValidationException::withMessages([
                'pos_open_order_id' => 'Create a sale from an order that is still open.',
            ]);
        }

        return $locked;
    }

    /**
     * @param  list<array{payment_method_id?: mixed, amount?: mixed, amount_tendered?: mixed, reference_number?: mixed}>  $payments
     * @return list<array{payment_method_id: int, payment_method_name: string, is_cash: bool, amount: string, amount_tendered: string, change_due: string, reference_number: string|null}>
     */
    private function preparedPayments(array $payments, float $total, string $mismatch = 'Payments must equal the sale total.'): array
    {
        $prepared = [];
        $applied = 0.0;
        $methodIds = [];

        foreach ($payments as $payment) {
            if (isset($payment['payment_method_id'])) {
                $methodIds[] = (int) $payment['payment_method_id'];
            }
        }

        $methods = $methodIds === []
            ? collect()
            : PaymentMethod::query()->whereIn('id', array_unique($methodIds))->get()->keyBy('id');

        foreach ($payments as $index => $payment) {
            $method = $methods->get((int) ($payment['payment_method_id'] ?? 0));

            if (! $method instanceof PaymentMethod || ! $method->is_active) {
                throw ValidationException::withMessages([
                    "payments.{$index}.payment_method_id" => 'Choose an active payment method.',
                ]);
            }

            $amount = round((float) $payment['amount'], 2);

            if ($amount < 0.01) {
                throw ValidationException::withMessages([
                    "payments.{$index}.amount" => 'Enter a payment amount.',
                ]);
            }

            $tendered = $payment['amount_tendered'] ?? null;
            $reference = isset($payment['reference_number']) ? trim((string) $payment['reference_number']) : '';
            $changeDue = 0.0;

            if ($method->is_cash || $method->asks_for_change) {
                $tenderedMessage = $method->asks_for_change
                    ? 'Enter the amount to change for.'
                    : 'Enter the amount tendered.';
                $shortMessage = $method->asks_for_change
                    ? 'Change for must cover the payment.'
                    : 'Amount tendered is less than the payment.';

                if ($tendered === null || $tendered === '') {
                    throw ValidationException::withMessages([
                        "payments.{$index}.amount_tendered" => $tenderedMessage,
                    ]);
                }

                if ((float) $tendered + 0.005 < $amount) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.amount_tendered" => $shortMessage,
                    ]);
                }

                $changeDue = round((float) $tendered - $amount, 2);
            }

            if (! $method->is_cash) {
                if ($reference === '') {
                    throw ValidationException::withMessages([
                        "payments.{$index}.reference_number" => 'Enter the reference number.',
                    ]);
                }

                if (! $method->asks_for_change) {
                    $tendered = $amount;
                }
            }

            $applied += $amount;
            $prepared[] = [
                'payment_method_id' => $method->id,
                'payment_method_name' => $method->name,
                'is_cash' => $method->is_cash,
                'amount' => number_format($amount, 2, '.', ''),
                'amount_tendered' => number_format((float) $tendered, 2, '.', ''),
                'change_due' => number_format($changeDue, 2, '.', ''),
                'reference_number' => $method->is_cash ? null : $reference,
            ];
        }

        if ($prepared === [] && abs($total) < 0.005) {
            return [[
                'payment_method_id' => null,
                'payment_method_name' => 'Free',
                'is_cash' => false,
                'amount' => '0.00',
                'amount_tendered' => '0.00',
                'change_due' => '0.00',
                'reference_number' => null,
            ]];
        }

        if ($prepared === []) {
            throw ValidationException::withMessages([
                'payments' => 'Add at least one payment.',
            ]);
        }

        if (abs($applied - $total) > 0.005) {
            throw ValidationException::withMessages([
                'payments' => $mismatch,
            ]);
        }

        return $prepared;
    }

    /**
     * @param  list<array{modifier_id?: mixed, option?: mixed}>  $selections
     * @return array{extra: float, included: float, snapshot: list<array{name: string, option: string, price: string}>}
     */
    private function selectedModifiers(CatalogItemVariant $variant, array $selections, int $index, int $branchId): array
    {
        $catalogItem = $variant->catalogItem;
        $extra = 0.0;
        $included = 0.0;
        $snapshot = [];

        foreach ($selections as $selection) {
            $option = trim((string) ($selection['option'] ?? ''));

            if ($option === '') {
                continue;
            }

            if ($catalogItem === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.modifiers" => 'That item does not have modifiers.',
                ]);
            }

            $modifierId = (int) ($selection['modifier_id'] ?? 0);
            $modifier = $catalogItem->modifiers->firstWhere('id', $modifierId);

            if (! $modifier instanceof Modifier || ! $modifier->is_active) {
                throw ValidationException::withMessages([
                    "items.{$index}.modifiers" => 'Choose a modifier that is enabled on this item.',
                ]);
            }

            if (! in_array($option, $modifier->options ?? [], true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.modifiers" => 'Choose a valid option for '.$modifier->name.'.',
                ]);
            }

            $price = $this->modifierOptionPrice($catalogItem, $modifierId, $option, $branchId);
            $extra += $price;

            if ($modifier->included_in_commission) {
                $included += $price;
            }

            $snapshot[] = [
                'name' => $modifier->name,
                'option' => $option,
                'price' => number_format($price, 2, '.', ''),
            ];
        }

        return [
            'extra' => $extra,
            'included' => $included,
            'snapshot' => $snapshot,
        ];
    }

    private function modifierOptionPrice(CatalogItem $item, int $modifierId, string $option, int $branchId): float
    {
        $row = $item->modifierOptionPrices
            ->first(fn (CatalogItemModifierOptionPrice $price): bool => $price->modifier_id === $modifierId && $price->option === $option);

        if ($row === null) {
            return 0.0;
        }

        if ($item->has_branch_pricing) {
            $branchPrice = $row->branchPrices->firstWhere('branch_id', $branchId);

            if ($branchPrice !== null) {
                return (float) $branchPrice->price;
            }
        }

        return (float) $row->price;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function enteredPrice(array $item, int $index): float
    {
        $price = $item['price'] ?? null;

        if (! is_numeric($price)) {
            throw ValidationException::withMessages([
                "items.{$index}.price" => 'Enter a price for this item.',
            ]);
        }

        return round((float) $price, 2);
    }

    private function unitPrice(CatalogItemVariant $variant, int $branchId): ?float
    {
        if ($variant->catalogItem?->has_branch_pricing) {
            $branchPrice = $variant->branchPrices->firstWhere('branch_id', $branchId);

            if ($branchPrice !== null && $branchPrice->price !== null) {
                return (float) $branchPrice->price;
            }
        }

        return $variant->price === null ? null : (float) $variant->price;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<string, EmployeeServiceCommission>  $rates
     * @return list<array{employee_id: int, employee_number: string, employee_name: string, role: string, rate: string, pool_size: int, commissionable_amount: string, amount: string}>
     */
    private function commissionsFor(CatalogItemVariant $variant, bool $isProduct, float $commissionable, array $item, int $index, Collection $employees, Collection $rates): array
    {
        $assignedIds = $this->employeeIds($item['assigned_employee_ids'] ?? []);
        $assistedIds = $this->employeeIds($item['assisted_employee_ids'] ?? []);

        if ($assignedIds === [] && $assistedIds === []) {
            return [];
        }

        if ($isProduct) {
            throw ValidationException::withMessages([
                "items.{$index}.assigned_employee_ids" => 'Products do not take assigned staff.',
            ]);
        }

        if (array_intersect($assignedIds, $assistedIds) !== []) {
            throw ValidationException::withMessages([
                "items.{$index}.assigned_employee_ids" => 'Choose each employee for only one role on a service.',
            ]);
        }

        $ids = [...$assignedIds, ...$assistedIds];
        $selected = $employees->only($ids);

        if ($selected->count() !== count($ids)) {
            throw ValidationException::withMessages([
                "items.{$index}.assigned_employee_ids" => 'Choose an active employee with a record.',
            ]);
        }

        $assigned = array_map(fn (int $id): array => [
            'employee' => $employees[$id],
            'rate' => (float) ($rates->get($variant->catalog_item_id.'-'.$id)?->assigned_rate ?? 0),
        ], $assignedIds);

        $assisted = array_map(fn (int $id): array => [
            'employee' => $employees[$id],
            'rate' => (float) ($rates->get($variant->catalog_item_id.'-'.$id)?->assisted_rate ?? 0),
        ], $assistedIds);

        return [
            ...$this->calculateServiceCommission->forPool($commissionable, CommissionRole::Assigned, $assigned),
            ...$this->calculateServiceCommission->forPool($commissionable, CommissionRole::Assisted, $assisted),
        ];
    }

    /**
     * @return list<int>
     */
    private function employeeIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_map(intval(...), $ids)));
    }

    /**
     * @param  array{
     *     items: list<array{catalog_item_variant_id: int, quantity: int, notes?: string|null, modifiers?: list<array{modifier_id: int, option: string}>}>,
     *     payments: list<array{payment_method_id: int, amount: mixed, amount_tendered?: mixed, reference_number?: string|null}>,
     *     delivery_method_id?: int|null,
     *     delivery_fee?: mixed
     * }  $attributes
     * @return array{
     *     number: string,
     *     has_cash: bool,
     *     total: float,
     *     change_due: float,
     *     amount_tendered: float,
     *     items: list<array{name: string, quantity: int, subtotal: string}>,
     *     payments: list<array{name: string, reference: string|null}>
     * }
     */
    /**
     * @param  array{
     *     items: list<array{catalog_item_variant_id: int, quantity: int, notes?: string|null, modifiers?: list<array{modifier_id: int, option: string}>}>,
     *     payments: list<array{payment_method_id: int, amount: mixed, amount_tendered?: mixed, reference_number?: string|null}>,
     *     delivery_method_id?: int|null,
     *     delivery_fee?: mixed,
     *     tax_fee_ids?: list<int>
     * }  $attributes
     * @param  array<int, int>  $held
     * @return array{
     *     delivery_method: DeliveryMethod|null,
     *     delivery_fee: float,
     *     subtotal: float,
     *     tax_rows: list<array{tax_fee: TaxFee, amount: string}>,
     *     tax_total: float,
     *     total: float,
     *     payments: list<array{payment_method_id: int, payment_method_name: string, is_cash: bool, amount: string, amount_tendered: string, change_due: string, reference_number: string|null}>,
     *     primary_payment: array{payment_method_id: int, payment_method_name: string, is_cash: bool, amount: string, amount_tendered: string, change_due: string, reference_number: string|null},
     *     has_cash: bool,
     *     amount_tendered: float,
     *     change_due: float,
     *     items: list<array{variant: CatalogItemVariant, product_name: string, variant_name: string, quantity: int, notes: string|null, modifiers: list<array{name: string, option: string, price: string}>, unit_price: string, line_total: string, decrement_inventory: bool}>
     * }
     */
    private function prepare(PosShift $shift, array $attributes, bool $lock, array $held = []): array
    {
        $deliveryMethod = null;
        $deliverySchedule = null;
        $preferredOn = null;
        $deliveryFee = 0.0;

        if (! empty($attributes['delivery_method_id'])) {
            $deliveryMethod = DeliveryMethod::query()->findOrFail($attributes['delivery_method_id']);

            if (! $deliveryMethod->is_active) {
                throw ValidationException::withMessages([
                    'delivery_method_id' => 'Choose an active delivery method.',
                ]);
            }

            $deliveryFee = array_key_exists('delivery_fee', $attributes) && $attributes['delivery_fee'] !== null
                ? (float) $attributes['delivery_fee']
                : (float) ($deliveryMethod->fee ?? 0);

            if ($deliveryMethod->uses_delivery_schedule) {
                $deliverySchedule = DeliverySchedule::query()->find($attributes['delivery_schedule_id'] ?? 0);
                $preferredOn = is_string($attributes['preferred_on'] ?? null) ? $attributes['preferred_on'] : '';

                if (! $deliverySchedule instanceof DeliverySchedule || ! $deliverySchedule->isPreferredSlotFor($shift->branch_id) || ! $deliverySchedule->includesDate($preferredOn)) {
                    throw ValidationException::withMessages([
                        'delivery_schedule_id' => 'Choose a preferred slot.',
                    ]);
                }
            }
        }

        $subtotal = 0.0;
        $preparedItems = [];
        $variants = $this->variantsFor($shift->branch_id, $attributes['items'], $lock);
        $inventories = $this->inventoriesFor($shift->branch_id, $variants, $lock);
        $commissionSources = $this->commissionSources($attributes['items'], $variants);

        foreach ($attributes['items'] as $index => $item) {
            $variant = $variants->get((int) ($item['catalog_item_variant_id'] ?? 0));

            if (! $variant instanceof CatalogItemVariant || ! $variant->is_active || ! $variant->catalogItem?->is_active) {
                throw ValidationException::withMessages([
                    "items.{$index}.catalog_item_variant_id" => 'That item is not available.',
                ]);
            }

            $quantity = (int) $item['quantity'];
            $isFree = filter_var($item['is_free'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $isProduct = $variant->catalogItem?->type === CatalogItemType::Product;

            if ($isProduct && ! $isFree) {
                $inventory = $inventories->get($variant->id);
                $onHand = ($inventory instanceof BranchInventory ? $inventory->available() : 0) + ($held[$variant->id] ?? 0);

                if ($quantity > $onHand) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => 'Only '.$onHand.' units are available at this branch.',
                    ]);
                }
            }

            $selectedModifiers = $this->selectedModifiers($variant, $item['modifiers'] ?? [], $index, $shift->branch_id);
            $listedPrice = $this->unitPrice($variant, $shift->branch_id);
            $basePrice = $variant->catalogItem?->ask_price_on_pos || $listedPrice === null
                ? $this->enteredPrice($item, $index)
                : $listedPrice;
            $unitPrice = $basePrice + $selectedModifiers['extra'];
            $lineTotal = round($unitPrice * $quantity, 2);
            $commissionable = round(($basePrice + $selectedModifiers['included']) * $quantity, 2);

            if ($isFree) {
                $unitPrice *= -1;
                $lineTotal *= -1;
            }

            $subtotal += $lineTotal;

            $preparedItems[] = [
                'variant' => $variant,
                'product_name' => $variant->catalogItem?->name ?? $variant->name,
                'variant_name' => $variant->name,
                'quantity' => $quantity,
                'notes' => isset($item['notes']) && is_string($item['notes']) ? trim($item['notes']) : null,
                'modifiers' => $selectedModifiers['snapshot'],
                'unit_price' => number_format($unitPrice, 2, '.', ''),
                'line_total' => number_format($lineTotal, 2, '.', ''),
                'decrement_inventory' => $isProduct && ! $isFree,
                'is_free' => $isFree,
                'commissions' => $isFree ? [] : $this->commissionsFor(
                    $variant,
                    $isProduct,
                    $commissionable,
                    $item,
                    $index,
                    $commissionSources['employees'],
                    $commissionSources['rates'],
                ),
            ];
        }

        $taxable = round($subtotal + $deliveryFee, 2);
        $taxRows = [];
        $taxTotal = 0.0;
        $taxFeeIds = array_values(array_unique(array_map(intval(...), $attributes['tax_fee_ids'] ?? [])));

        foreach (TaxFee::query()->where('is_active', true)->whereIn('id', $taxFeeIds)->orderBy('name')->orderBy('id')->get() as $taxFee) {
            $amount = $taxFee->type === TaxFeeType::Percent
                ? round($taxable * ((float) $taxFee->rate) / 100, 2)
                : (float) $taxFee->rate;

            $taxTotal += $amount;
            $taxRows[] = [
                'tax_fee' => $taxFee,
                'amount' => number_format($amount, 2, '.', ''),
            ];
        }

        $total = round($taxable + $taxTotal, 2);

        if ($total < -0.005) {
            throw ValidationException::withMessages([
                'items' => 'A free line cannot make the sale total less than zero.',
            ]);
        }

        $hotelCredit = $this->hotelCredit($shift, $attributes, $total, $lock);
        $due = round($total - $hotelCredit, 2);

        if ($hotelCredit > 0.005 && $due < 0.005) {
            $preparedPayments = [[
                'payment_method_id' => null,
                'payment_method_name' => 'Hotel payment',
                'is_cash' => false,
                'amount' => '0.00',
                'amount_tendered' => '0.00',
                'change_due' => '0.00',
                'reference_number' => null,
            ]];
        } else {
            $preparedPayments = $this->preparedPayments(
                $attributes['payments'] ?? [],
                $due,
                $hotelCredit > 0.005 ? 'Payments must equal the amount due.' : 'Payments must equal the sale total.',
            );
        }

        $paymentNames = collect($preparedPayments)->pluck('payment_method_name')->filter();

        if ($hotelCredit > 0.005 && ! $paymentNames->contains('Hotel payment')) {
            $paymentNames->push('Hotel payment');
        }

        return [
            'delivery_method' => $deliveryMethod,
            'delivery_schedule' => $deliverySchedule,
            'preferred_on' => $preferredOn,
            'delivery_fee' => $deliveryFee,
            'subtotal' => $subtotal,
            'tax_rows' => $taxRows,
            'tax_total' => $taxTotal,
            'total' => $total,
            'hotel_credit' => $hotelCredit,
            'payment_method_name' => $paymentNames->unique()->implode(' + '),
            'payments' => $preparedPayments,
            'primary_payment' => $preparedPayments[0],
            'has_cash' => collect($preparedPayments)->contains(fn (array $payment): bool => $payment['is_cash']),
            'amount_tendered' => collect($preparedPayments)->sum(fn (array $payment): float => (float) $payment['amount_tendered']),
            'change_due' => collect($preparedPayments)->sum(fn (array $payment): float => (float) $payment['change_due']),
            'items' => $preparedItems,
        ];
    }

    /**
     * @param  array<int, int>  $held
     */
    public function quote(PosShift $shift, array $attributes, array $held = []): array
    {
        if (! $shift->isOpen()) {
            throw ValidationException::withMessages([
                'status' => 'Open a shift before recording a sale.',
            ]);
        }

        return [
            ...$this->receiptLines($shift, $attributes, false, $held),
            'number' => $this->nextNumber($shift->branch_id, false),
        ];
    }

    /**
     * @param  array{
     *     items: list<array{catalog_item_variant_id: int, quantity: int, notes?: string|null, modifiers?: list<array{modifier_id: int, option: string}>}>,
     *     payments: list<array{payment_method_id: int, amount: mixed, amount_tendered?: mixed, reference_number?: string|null}>,
     *     delivery_method_id?: int|null,
     *     delivery_fee?: mixed
     * }  $attributes
     * @param  array<int, int>  $held
     * @return array{
     *     has_cash: bool,
     *     total: float,
     *     change_due: float,
     *     amount_tendered: float,
     *     items: list<array{name: string, quantity: int, subtotal: string}>,
     *     payments: list<array{name: string, reference: string|null}>
     * }
     */
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function hotelCredit(PosShift $shift, array $attributes, float $total, bool $lock): float
    {
        if (! filter_var($attributes['apply_hotel_payment'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return 0.0;
        }

        $stayId = $attributes['hotel_stay_id'] ?? null;

        if ($stayId === null || $stayId === '') {
            throw ValidationException::withMessages([
                'apply_hotel_payment' => 'Choose a checked-in guest before applying a hotel payment.',
            ]);
        }

        $query = HotelStay::query()->whereKey($stayId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $stay = $query->first();

        if (! $stay instanceof HotelStay || ! $stay->isCheckedIn() || $stay->branch_id !== $shift->branch_id) {
            throw ValidationException::withMessages([
                'apply_hotel_payment' => 'Choose a guest who is still checked in.',
            ]);
        }

        $paid = (float) $stay->payments()->sum('amount');
        $used = (float) $stay->sales()->whereNull('refunded_at')->sum('hotel_credit');
        $available = round($paid - $used, 2);

        if ($available < 0.01) {
            throw ValidationException::withMessages([
                'apply_hotel_payment' => 'This guest has no hotel payment left to apply.',
            ]);
        }

        return round(min($available, $total), 2);
    }

    /**
     * @param  array<string, mixed>  $prepared
     * @return list<array{name: string, reference: string|null}>
     */
    private function receiptPayments(array $prepared): array
    {
        $payments = array_map(fn (array $payment): array => [
            'name' => $payment['payment_method_name'],
            'reference' => $payment['reference_number'],
        ], $prepared['payments']);

        if (($prepared['hotel_credit'] ?? 0) > 0.005 && ! collect($payments)->contains(fn (array $payment): bool => $payment['name'] === 'Hotel payment')) {
            $payments[] = ['name' => 'Hotel payment', 'reference' => null];
        }

        return $payments;
    }

    private function receiptLines(PosShift $shift, array $attributes, bool $lock, array $held = []): array
    {
        $prepared = $this->prepare($shift, $attributes, $lock, $held);

        return [
            'has_cash' => $prepared['has_cash'],
            'total' => $prepared['total'],
            'change_due' => $prepared['change_due'],
            'amount_tendered' => $prepared['amount_tendered'],
            'items' => array_map(fn (array $item): array => [
                'name' => trim(($item['product_name'] ?? '').' '.($item['variant_name'] ?? '').(($item['is_free'] ?? false) ? ' Free' : '')),
                'quantity' => $item['quantity'],
                'subtotal' => Peso::format($item['line_total']),
                'assigned' => $this->commissionNames($item['commissions'] ?? [], CommissionRole::Assigned),
                'assisted' => $this->commissionNames($item['commissions'] ?? [], CommissionRole::Assisted),
            ], $prepared['items']),
            'payments' => $this->receiptPayments($prepared),
            'taxes' => array_map(fn (array $row): array => [
                'name' => $row['tax_fee']->name,
                'amount' => Peso::format($row['amount']),
            ], $prepared['tax_rows']),
        ];
    }

    /**
     * @param  list<array{employee_name?: mixed, role?: mixed}>  $commissions
     * @return list<string>
     */
    private function commissionNames(array $commissions, CommissionRole $role): array
    {
        $names = [];

        foreach ($commissions as $commission) {
            if (($commission['role'] ?? null) !== $role->value) {
                continue;
            }

            $name = trim((string) ($commission['employee_name'] ?? ''));

            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function assignedNumber(int $branchId, mixed $requested): string
    {
        if (is_string($requested) && preg_match('/^POS-\d{8}-\d{4}$/', $requested) === 1) {
            $taken = PosSale::query()
                ->withoutGlobalScope(TestingMode::SCOPE)
                ->where('branch_id', $branchId)
                ->where('number', $requested)
                ->lockForUpdate()
                ->exists();

            if (! $taken) {
                return $requested;
            }
        }

        return $this->nextNumber($branchId);
    }

    private function nextNumber(int $branchId, bool $lock = true): string
    {
        $prefix = now()->format('Ymd');
        $latestNumber = PosSale::query()
            ->withoutGlobalScope(TestingMode::SCOPE)
            ->where('branch_id', $branchId)
            ->whereDate('sold_at', now()->toDateString())
            ->orderByDesc('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->value('number');

        $sequence = 1;

        if (is_string($latestNumber) && preg_match('/-(\d+)$/', $latestNumber, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return sprintf('POS-%s-%04d', $prefix, $sequence);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return Collection<int, CatalogItemVariant>
     */
    private function variantsFor(int $branchId, array $items, bool $lock): Collection
    {
        $ids = [];

        foreach ($items as $item) {
            $ids[] = (int) ($item['catalog_item_variant_id'] ?? 0);
        }

        $ids = array_values(array_unique(array_filter($ids)));

        $query = CatalogItemVariant::query()
            ->with([
                'catalogItem.modifiers',
                'catalogItem.modifierOptionPrices.branchPrices' => fn ($query) => $query->where('branch_id', $branchId),
                'branchPrices' => fn ($query) => $query->where('branch_id', $branchId),
            ])
            ->whereIn('id', $ids)
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /**
     * @param  Collection<int, CatalogItemVariant>  $variants
     * @return Collection<int, BranchInventory>
     */
    private function inventoriesFor(int $branchId, Collection $variants, bool $lock): Collection
    {
        $ids = $variants
            ->filter(fn (CatalogItemVariant $variant): bool => $variant->catalogItem?->type === CatalogItemType::Product)
            ->modelKeys();

        if ($ids === []) {
            return collect();
        }

        $query = BranchInventory::query()
            ->where('branch_id', $branchId)
            ->whereIn('catalog_item_variant_id', $ids)
            ->orderBy('catalog_item_variant_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('catalog_item_variant_id');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<int, CatalogItemVariant>  $variants
     * @return array{employees: Collection<int, Employee>, rates: Collection<string, EmployeeServiceCommission>}
     */
    private function commissionSources(array $items, Collection $variants): array
    {
        $employeeIds = [];
        $catalogIds = [];

        foreach ($items as $item) {
            $ids = [
                ...$this->employeeIds($item['assigned_employee_ids'] ?? []),
                ...$this->employeeIds($item['assisted_employee_ids'] ?? []),
            ];

            if ($ids === []) {
                continue;
            }

            $variant = $variants->get((int) ($item['catalog_item_variant_id'] ?? 0));

            if (! $variant instanceof CatalogItemVariant) {
                continue;
            }

            array_push($employeeIds, ...$ids);
            $catalogIds[] = $variant->catalog_item_id;
        }

        if ($employeeIds === []) {
            return ['employees' => collect(), 'rates' => collect()];
        }

        return [
            'employees' => Employee::query()
                ->whereKey(array_unique($employeeIds))
                ->where('is_active', true)
                ->whereHas('profile')
                ->get()
                ->keyBy('id'),
            'rates' => EmployeeServiceCommission::query()
                ->whereIn('catalog_item_id', array_unique($catalogIds))
                ->whereIn('employee_id', array_unique($employeeIds))
                ->get()
                ->keyBy(fn (EmployeeServiceCommission $rate): string => $rate->catalog_item_id.'-'.$rate->employee_id),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $preparedItems
     */
    private function storeSaleItems(PosSale $sale, array $preparedItems): void
    {
        if ($preparedItems === []) {
            return;
        }

        $timestamp = now();
        $rows = [];
        $commissions = [];

        foreach ($preparedItems as $prepared) {
            /** @var CatalogItemVariant $variant */
            $variant = $prepared['variant'];
            $rows[] = [
                'pos_sale_id' => $sale->id,
                'catalog_item_variant_id' => $variant->id,
                'product_name' => $variant->catalogItem?->name ?? $variant->name,
                'variant_name' => $variant->name,
                'sku' => $variant->sku,
                'notes' => $prepared['notes'] !== '' && $prepared['notes'] !== null ? $prepared['notes'] : null,
                'modifiers' => $prepared['modifiers'] === [] ? null : json_encode($prepared['modifiers']),
                'quantity' => $prepared['quantity'],
                'unit_price' => $prepared['unit_price'],
                'line_total' => $prepared['line_total'],
                'is_free' => (bool) $prepared['is_free'],
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
            $commissions[] = $prepared['commissions'];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            PosSaleItem::query()->withoutGlobalScope(TestingMode::SCOPE)->insert($chunk);
        }

        $saved = PosSaleItem::query()
            ->withoutGlobalScope(TestingMode::SCOPE)
            ->where('pos_sale_id', $sale->id)
            ->orderBy('id')
            ->get();
        $commissionRows = [];

        foreach ($saved as $index => $item) {
            foreach ($commissions[$index] ?? [] as $commission) {
                $commissionRows[] = [
                    'pos_sale_item_id' => $item->id,
                    'employee_id' => $commission['employee_id'],
                    'employee_number' => $commission['employee_number'],
                    'employee_name' => $commission['employee_name'],
                    'role' => $commission['role'],
                    'rate' => $commission['rate'],
                    'pool_size' => $commission['pool_size'],
                    'commissionable_amount' => $commission['commissionable_amount'],
                    'amount' => $commission['amount'],
                    'waived_at' => null,
                    'waived_by_employee_number' => null,
                    'waived_by_name' => null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
        }

        foreach (array_chunk($commissionRows, 200) as $chunk) {
            PosSaleItemCommission::query()->withoutGlobalScope(TestingMode::SCOPE)->insert($chunk);
        }
    }

    /**
     * @param  list<array{variant: CatalogItemVariant, quantity: int, decrement_inventory: bool}>  $preparedItems
     */
    private function decrementInventories(int $branchId, array $preparedItems): void
    {
        $quantities = [];

        foreach ($preparedItems as $prepared) {
            if (! $prepared['decrement_inventory']) {
                continue;
            }

            $variantId = $prepared['variant']->id;
            $quantities[$variantId] = ($quantities[$variantId] ?? 0) + $prepared['quantity'];
        }

        foreach (array_chunk($quantities, 200, true) as $chunk) {
            $cases = [];

            foreach ($chunk as $variantId => $quantity) {
                $cases[] = 'when '.(int) $variantId.' then quantity - '.(int) $quantity;
            }

            BranchInventory::query()
                ->where('branch_id', $branchId)
                ->whereIn('catalog_item_variant_id', array_keys($chunk))
                ->update([
                    'quantity' => DB::raw('case catalog_item_variant_id '.implode(' ', $cases).' else quantity end'),
                ]);
        }
    }
}
