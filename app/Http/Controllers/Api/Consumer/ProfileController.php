<?php

namespace App\Http\Controllers\Api\Consumer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Consumer\UpdateProfileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * ProfileController
 *
 * Authenticated consumer profile read and update.
 */
class ProfileController extends Controller
{
    /**
     * Get the authenticated consumer's profile.
     *
     * GET /api/v1/me/profile
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data'    => [
                'id'            => $user->id,
                'name'          => $user->name,
                'email'         => $user->email,
                'phone'         => $user->phone,
                'role'          => $user->role,
                'status'        => $user->status,
                'gstin'         => $user->gstin ?? $user->vendor?->gstin,
                'business_name' => $user->vendor?->business_name,
                'vendor_id'     => $user->vendor_id,
                'created_at'    => $user->created_at,
            ],
        ]);
    }

    /**
     * Update the authenticated consumer's profile.
     *
     * PATCH /api/v1/me/profile
     */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->update($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data'    => [
                'id'            => $user->id,
                'name'          => $user->name,
                'email'         => $user->email,
                'phone'         => $user->phone,
                'role'          => $user->role,
                'status'        => $user->status,
                'gstin'         => $user->gstin ?? $user->vendor?->gstin,
                'business_name' => $user->vendor?->business_name,
                'vendor_id'     => $user->vendor_id,
                'created_at'    => $user->created_at,
            ],
        ]);
    }

    /**
     * Change the password. Signs out every other device; the current session stays.
     *
     * PUT /api/v1/me/password
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password'         => ['required', 'string', 'min:8', 'max:255', 'confirmed', 'different:current_password'],
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();

        $current = $user->currentAccessToken();
        $user->tokens()->when($current && isset($current->id), fn ($q) => $q->where('id', '!=', $current->id))->delete();

        return response()->json(['success' => true, 'message' => 'Password changed. Other devices have been signed out.']);
    }

    /**
     * Delete the authenticated consumer's account.
     *
     * DELETE /api/v1/me/profile or DELETE /api/v1/me/account
     */
    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();

        // Revoke all tokens
        if ($user->tokens()) {
            $user->tokens()->delete();
        }

        // Soft delete user account
        $user->delete();

        return response()->json([
            'success' => true,
            'message' => 'Account deleted successfully.',
        ]);
    }
}
