<?php

namespace Cartxis\Cart\Support;

use Cartxis\Product\Models\Product;

class PurchaseQuantityRule
{
    /**
     * Effective minimum purchase quantity for the product.
     */
    public static function minQuantity(Product $product): int
    {
        if ($product->sold_individually) {
            return 1;
        }

        return max(1, (int) ($product->min_quantity ?? 1));
    }

    /**
     * Effective maximum purchase quantity, or null when unlimited (stock aside).
     */
    public static function maxQuantity(Product $product): ?int
    {
        if ($product->sold_individually) {
            return 1;
        }

        $max = $product->max_quantity;

        return $max !== null && (int) $max > 0 ? (int) $max : null;
    }

    /**
     * Quantity step / sold-in-multiples value.
     */
    public static function qtyIncrements(Product $product): int
    {
        if ($product->sold_individually) {
            return 1;
        }

        return max(1, (int) ($product->qty_increments ?? 1));
    }

    /**
     * Snapshot of purchase rules for cart lines and API payloads.
     *
     * @return array{min_quantity: int, max_quantity: int|null, qty_increments: int, sold_individually: bool}
     */
    public static function snapshot(Product $product): array
    {
        return [
            'min_quantity' => self::minQuantity($product),
            'max_quantity' => self::maxQuantity($product),
            'qty_increments' => self::qtyIncrements($product),
            'sold_individually' => (bool) $product->sold_individually,
        ];
    }

    /**
     * Validate a resulting line quantity against product purchase rules.
     * Returns an error message, or null when valid.
     */
    public static function validate(Product $product, int $quantity): ?string
    {
        if ($quantity < 1) {
            return 'Quantity must be at least 1';
        }

        $min = self::minQuantity($product);
        $max = self::maxQuantity($product);
        $step = self::qtyIncrements($product);

        if ($quantity < $min) {
            return "Minimum purchase quantity for {$product->name} is {$min}";
        }

        if ($max !== null && $quantity > $max) {
            return "Maximum purchase quantity for {$product->name} is {$max}";
        }

        if ($step > 1 && $quantity % $step !== 0) {
            return "Quantity for {$product->name} must be in multiples of {$step}";
        }

        return null;
    }

    /**
     * Whether the resulting quantity violates purchase rules.
     */
    public static function fails(Product $product, int $quantity): bool
    {
        return self::validate($product, $quantity) !== null;
    }
}
