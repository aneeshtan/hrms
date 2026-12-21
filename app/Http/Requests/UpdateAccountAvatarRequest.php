<?php

namespace App\Http\Requests;

use App\Rules\AvatarColour;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAccountAvatarRequest extends FormRequest
{
    /** Hairstyles and head coverings hr-office-sprite.js draws. */
    public const STYLES = ['S', 'N', 'C', 'L', 'B', 'P', 'O', 'A', 'K', 'M', 'H', 'T'];

    /** How many outfits hr-office-sprite.js draws, numbered from 0. */
    public const OUTFITS = 16;

    /** Anyone signed in may choose their own character. */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * The choices match the ones hr-office-sprite.js draws: a colour is one of its swatches or any '#rrggbb'. The
     * choices added later (legs to shoes, hat, accent and the last extras) may be left out, so a character saved
     * before them still saves as it was. Sending no avatar goes back to the suggested character.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'avatar' => ['nullable', 'array'],
            'avatar.skin' => ['required_with:avatar', new AvatarColour(10)],
            'avatar.style' => ['required_with:avatar', 'string', 'in:'.implode(',', self::STYLES)],
            'avatar.hair' => ['required_with:avatar', new AvatarColour(16)],
            'avatar.top' => ['required_with:avatar', new AvatarColour(24)],
            'avatar.outfit' => ['required_with:avatar', 'integer', 'between:0,'.(self::OUTFITS - 1)],
            'avatar.pants' => ['required_with:avatar', new AvatarColour(12)],
            'avatar.beard' => ['required_with:avatar', 'string', 'in:none,stubble,moustache,goatee,beard'],
            'avatar.glasses' => ['required_with:avatar', 'boolean'],
            'avatar.scarf' => ['required_with:avatar', 'boolean'],
            'avatar.headphones' => ['required_with:avatar', 'boolean'],
            'avatar.legs' => ['sometimes', 'string', 'in:trousers,skirt,shorts'],
            'avatar.shoes' => ['sometimes', new AvatarColour(6)],
            'avatar.hat' => ['sometimes', 'string', 'in:none,cap,beanie,earmuffs,party,crown'],
            'avatar.accent' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'avatar.shades' => ['sometimes', 'boolean'],
            'avatar.lanyard' => ['sometimes', 'boolean'],
            'avatar.earrings' => ['sometimes', 'boolean'],
        ];
    }
}
