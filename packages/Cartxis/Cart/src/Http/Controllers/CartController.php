<?php

namespace Cartxis\Cart\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Session;
use Cartxis\Core\Services\ThemeViewResolver;
use Cartxis\Cart\Services\CartTaxCalculator;
use Cartxis\Cart\Services\CartShippingCalculator;
use Cartxis\Cart\Support\CartTypeHelper;
use Cartxis\Cart\Support\PurchaseQuantityRule;
use Cartxis\Product\Models\Product;
use Inertia\Inertia;
use Inertia\Response;

class CartController extends Controller
{
    /**
     * @var ThemeViewResolver
     */
    protected $themeResolver;

    /**
     * Create a new controller instance.
     *
     * @param ThemeViewResolver $themeResolver
     */
    public function __construct(ThemeViewResolver $themeResolver)
    {
        $this->themeResolver = $themeResolver;
    }

    /**
     * Display the shopping cart page
     */
    public function index(): Response
    {
        // Get cart items from session
        $items = $this->getCartItems();
        
        // Calculate subtotal
        $subtotal = collect($items)->sum(fn($item) => $item['price'] * $item['quantity']);
        
        // Apply coupon discount if any
        $couponData = Session::get('cart_coupon');
        $discountAmount = $couponData['discount_amount'] ?? 0;
        
        // Customer address (TODO: get from user profile or session)
        $customerAddress = [];
        
        // Calculate taxes
        $taxCalculator = new CartTaxCalculator();
        $taxResult = $taxCalculator->calculate($items, $customerAddress);

        $requiresShipping = CartTypeHelper::cartRequiresShipping($items);
        $shippingCost = 0;
        $shippingResult = ['options' => [], 'default' => null];

        if ($requiresShipping) {
            $shippingCalculator = new CartShippingCalculator();
            $shippingResult = $shippingCalculator->calculate($items, $customerAddress);
            $selectedShipping = $shippingResult['default'] ?? null;
            $shippingCost = $selectedShipping['cost'] ?? 0;
        } else {
            $selectedShipping = null;
        }

        // Calculate grand total
        $taxTotal = $taxResult['total'];
        $grandTotal = $subtotal + $taxTotal + $shippingCost - $discountAmount;

        return Inertia::render($this->themeResolver->resolve('Cart/Index'), [
            'pageTitle' => 'Shopping Cart',
            'cartSummary' => [
                'subtotal' => round($subtotal, 2),
                'discount' => round($discountAmount, 2),
                'coupon' => $couponData,
                'requires_shipping' => $requiresShipping,
                'taxes' => [
                    'breakdown' => $taxResult['breakdown'],
                    'total' => round($taxTotal, 2),
                ],
                'shipping' => [
                    'options' => $shippingResult['options'],
                    'selected' => $selectedShipping,
                    'cost' => round($shippingCost, 2),
                ],
                'total' => round(max(0, $grandTotal), 2),
            ],
        ]);
    }
    
    /**
     * Get cart items from session
     */
    private function getCartItems(): array
    {
        $items = Session::get('cart', []);
        
        // Enrich items with product data if needed
        foreach ($items as &$item) {
            if (! isset($item['tax_class_id']) || ! isset($item['weight']) || ! isset($item['type']) || ! array_key_exists('requires_shipping', $item)) {
                $product = Product::find($item['product_id']);
                if ($product) {
                    $item['tax_class_id'] = $item['tax_class_id'] ?? $product->tax_class_id;
                    $item['weight'] = $item['weight'] ?? $product->weight;
                    $snapshot = CartTypeHelper::snapshotFromProduct($product);
                    $item['type'] = $item['type'] ?? $snapshot['type'];
                    $item['requires_shipping'] = $item['requires_shipping'] ?? $snapshot['requires_shipping'];
                }
            }
        }

        return $items;
    }
    
    /**
     * Add item to cart
     */
    public function add(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => 'required|integer|min:1',
        ]);
        
        $product = Product::with('mainImage')->find($request->product_id);

        if (! $product || $product->status !== 'enabled') {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Product not available'], 400);
            }

            return back()->with('error', 'Product not available');
        }

        if (! CartTypeHelper::canAddToCart($product)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'This product requires a quote request and cannot be added to the cart'], 400);
            }

            return back()->with('error', 'This product requires a quote request and cannot be added to the cart');
        }

        // Get existing cart
        $cart = Session::get('cart', []);
        if (function_exists('apply_filters')) {
            $cart = apply_filters('cart.items', $cart);
        }

        $itemPayload = [
            'product' => $product,
            'quantity' => (int) $request->quantity,
            'request' => $request,
        ];

        if (function_exists('do_action')) {
            do_action('cart.item.adding', $itemPayload, $cart);
        }

        if (function_exists('apply_filters')) {
            $itemPayload = apply_filters('cart.item.adding', $itemPayload, $cart);
        }

        $addQty = (int) ($itemPayload['quantity'] ?? $request->quantity);
        $existingQty = 0;
        foreach ($cart as $item) {
            if ((int) $item['product_id'] === (int) $request->product_id) {
                $existingQty = (int) $item['quantity'];
                break;
            }
        }
        $resultingQty = $existingQty + $addQty;

        if ($purchaseError = PurchaseQuantityRule::validate($product, $resultingQty)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $purchaseError], 400);
            }

            return back()->with('error', $purchaseError);
        }

        if (CartTypeHelper::hasInsufficientStock($product, $resultingQty)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Insufficient stock available'], 400);
            }

            return back()->with('error', 'Insufficient stock');
        }

        $rules = PurchaseQuantityRule::snapshot($product);

        // Check if product already in cart
        $found = false;
        foreach ($cart as &$item) {
            if ($item['product_id'] == $request->product_id) {
                $item['quantity'] = $resultingQty;
                $item = array_merge($item, $rules);
                $found = true;
                break;
            }
        }
        unset($item);

        // Add new item if not found
        if (! $found) {
            $snapshot = CartTypeHelper::snapshotFromProduct($product);
            $newItem = array_merge([
                'id' => uniqid('cart_'),
                'product_id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'sku' => $product->sku,
                'price' => $product->special_price ?? $product->price,
                'quantity' => $addQty,
                'image' => $product->mainImage?->url,
                'tax_class_id' => $product->tax_class_id,
                'weight' => $product->weight,
                'type' => $snapshot['type'],
                'requires_shipping' => $snapshot['requires_shipping'],
            ], $rules);

            if (isset($itemPayload['vendor_id'])) {
                $newItem['vendor_id'] = $itemPayload['vendor_id'];
            }

            if (function_exists('apply_filters')) {
                $newItem = apply_filters('cart.item.added', $newItem, $product, $itemPayload);
            }

            $cart[] = $newItem;
        }

        if (function_exists('apply_filters')) {
            $cart = apply_filters('cart.items', $cart);
        }

        Session::put('cart', $cart);
        
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Product added to cart successfully',
                'items' => $cart,
                'count' => collect($cart)->sum('quantity'),
                'subtotal' => collect($cart)->sum(fn($item) => $item['price'] * $item['quantity']),
            ]);
        }
        
        return back()->with('success', 'Product added to cart');
    }
    
    /**
     * Update cart item quantity
     */
    public function update(Request $request, $index)
    {
        $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);
        
        $cart = Session::get('cart', []);
        
        if (! isset($cart[$index])) {
            return back()->with('error', 'Item not found');
        }

        $product = Product::find($cart[$index]['product_id'] ?? null);
        $quantity = (int) $request->quantity;

        if ($product) {
            if ($purchaseError = PurchaseQuantityRule::validate($product, $quantity)) {
                return back()->with('error', $purchaseError);
            }

            if (CartTypeHelper::hasInsufficientStock($product, $quantity)) {
                return back()->with('error', 'Insufficient stock');
            }

            $cart[$index] = array_merge($cart[$index], PurchaseQuantityRule::snapshot($product));
        }

        $cart[$index]['quantity'] = $quantity;
        Session::put('cart', $cart);

        return back()->with('success', 'Cart updated');
    }
    
    /**
     * Remove item from cart
     */
    public function remove($index)
    {
        $cart = Session::get('cart', []);
        
        if (isset($cart[$index])) {
            unset($cart[$index]);
            $cart = array_values($cart); // Reindex array
            Session::put('cart', $cart);
            return back()->with('success', 'Item removed from cart');
        }
        
        return back()->with('error', 'Item not found');
    }
    
    /**
     * Clear all cart items
     */
    public function clear()
    {
        Session::forget('cart');
        return back()->with('success', 'Cart cleared');
    }
}
