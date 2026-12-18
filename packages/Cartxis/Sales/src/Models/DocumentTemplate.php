<?php

namespace Cartxis\Sales\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'body_html',
        'css',
        'variables',
        'is_active',
        'is_system',
    ];

    protected $casts = [
        'variables' => 'array',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
    ];

    public static function findByCode(string $code): ?self
    {
        return static::query()->where('code', $code)->where('is_active', true)->first();
    }

    /**
     * Replace {placeholders} in HTML with provided values.
     */
    public function renderBody(array $data): string
    {
        $html = (string) ($this->body_html ?? '');

        foreach ($data as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $html = str_replace('{'.$key.'}', (string) ($value ?? ''), $html);
            }
        }

        return $html;
    }
}
