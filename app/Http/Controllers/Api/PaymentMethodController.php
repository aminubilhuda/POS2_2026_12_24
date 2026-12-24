<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PaymentMethod::query()->orderBy('sort')->orderBy('id');

        if ($request->boolean('only_active', false)) {
            $query->where('is_active', true);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', 'in:cash,qris,transfer,card,credit'],
            'detail' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer'],
        ]);

        $method = PaymentMethod::create([
            'name' => $validated['name'],
            'type' => $validated['type'],
            'detail' => $validated['detail'] ?? [],
            'is_active' => $validated['is_active'] ?? true,
            'sort' => $validated['sort'] ?? 10,
        ]);

        return response()->json(['data' => $method], 201);
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'type' => ['sometimes', 'required', 'in:cash,qris,transfer,card,credit'],
            'detail' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer'],
        ]);

        $paymentMethod->update($validated);

        return response()->json(['data' => $paymentMethod]);
    }
}
