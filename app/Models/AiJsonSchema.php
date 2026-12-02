<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class AiJsonSchema extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    protected $fillable = [
        'namespace', 'schema_key', 'version', 'name', 'schema_content', 'schema_sha256',
        'source_file', 'json_schema_id', 'json_schema_dialect', 'dependencies',
        'status', 'change_note', 'created_by', 'published_at',
    ];

    protected $casts = [
        'dependencies' => 'array',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(static function (AiJsonSchema $schema): void {
            if ($schema->getOriginal('status') === self::PUBLISHED) {
                throw new RuntimeException("Schema {$schema->namespace}/{$schema->schema_key}@{$schema->version} is published and fixed; add a new version instead.");
            }
        });

        static::deleting(static function (AiJsonSchema $schema): void {
            if ($schema->status === self::PUBLISHED) {
                throw new RuntimeException("Schema {$schema->namespace}/{$schema->schema_key}@{$schema->version} is published and is never deleted.");
            }
        });
    }

    public function phaseLinks(): HasMany
    {
        return $this->hasMany(AiPhaseSchema::class, 'schema_id');
    }

    /**
     * The fingerprint of every field a draft is edited by. The edit form carries the one it was opened with, and a save
     * is refused once any of these fields was saved since. schema_sha256 stays the hash of the JSON alone.
     */
    public function draftStamp(): string
    {
        return hash('sha256', json_encode(
            [$this->namespace, $this->schema_key, $this->version, $this->name, $this->schema_content, $this->change_note],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }
}
