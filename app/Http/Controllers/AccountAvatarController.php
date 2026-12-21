<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAccountAvatarRequest;
use App\Models\StaffProfile;
use App\Rules\AvatarColour;
use Illuminate\Http\JsonResponse;

class AccountAvatarController extends Controller
{
    /**
     * Saves the signed-in person's own Live office character, or clears it so the suggested one is drawn again.
     */
    public function update(UpdateAccountAvatarRequest $request): JsonResponse
    {
        $avatar = $request->validated('avatar');
        if ($avatar !== null) {
            $avatar = [
                'skin' => AvatarColour::normalise($avatar['skin']),
                'style' => (string) $avatar['style'],
                'hair' => AvatarColour::normalise($avatar['hair']),
                'top' => AvatarColour::normalise($avatar['top']),
                'outfit' => (int) $avatar['outfit'],
                'pants' => AvatarColour::normalise($avatar['pants']),
                'beard' => (string) $avatar['beard'],
                'glasses' => (bool) $avatar['glasses'],
                'scarf' => (bool) $avatar['scarf'],
                'headphones' => (bool) $avatar['headphones'],
                ...array_filter([
                    'legs' => isset($avatar['legs']) ? (string) $avatar['legs'] : null,
                    'shoes' => isset($avatar['shoes']) ? AvatarColour::normalise($avatar['shoes']) : null,
                    'hat' => isset($avatar['hat']) ? (string) $avatar['hat'] : null,
                    'accent' => isset($avatar['accent']) ? strtolower((string) $avatar['accent']) : null,
                    'shades' => array_key_exists('shades', $avatar) ? (bool) $avatar['shades'] : null,
                    'lanyard' => array_key_exists('lanyard', $avatar) ? (bool) $avatar['lanyard'] : null,
                    'earrings' => array_key_exists('earrings', $avatar) ? (bool) $avatar['earrings'] : null,
                ], fn (mixed $value): bool => $value !== null),
            ];
        }

        $profile = StaffProfile::query()->where('user_id', $request->user()->id)->first() ?? new StaffProfile;
        $profile->user_id = $request->user()->id;
        $profile->avatar = $avatar;
        $profile->save();

        return response()->json(['data' => ['avatar' => $avatar]]);
    }
}
