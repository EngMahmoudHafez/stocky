<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: one row per sensitive operation in audit_logs
 * («سجل العمليات»): who, what, which document, which branch, before/after.
 *
 *   AuditLog::record('sale.delete', $sale, ['before' => [...]]);
 *
 * Cheap (one INSERT) and never breaks the operation: any failure is caught
 * and written to the Laravel log instead. Called inside a document's
 * transaction the row is rolled back with the document (nothing happened);
 * refusals that must be kept (over-limit attempts) are recorded outside it.
 */
final class AuditLog
{
    private static ?bool $ready = null;

    /**
     * @param  Model|array{0:string,1:int|null}|null  $subject  a model, or [type, id]
     * @param  array{before?:mixed, after?:mixed, meta?:array, warehouse_id?:int|null, ref?:string|null, user_id?:int|null}  $data
     */
    public static function record(string $action, Model|array|null $subject = null, array $data = []): void
    {
        try {
            if (self::$ready === null) {
                self::$ready = Schema::hasTable('audit_logs');
            }
            if (! self::$ready) {
                return;
            }
            [$type, $id] = self::subject($subject);
            $warehouseId = $data['warehouse_id'] ?? ($subject instanceof Model ? ($subject->getAttribute('warehouse_id') ?? null) : null);
            $ref = $data['ref'] ?? ($subject instanceof Model ? ($subject->getAttribute('Ref') ?? null) : null);
            $request = app()->bound('request') ? request() : null;

            DB::table('audit_logs')->insert([
                'user_id' => $data['user_id'] ?? Auth::id() ?? optional($request?->user('api'))->id,
                'action' => mb_substr($action, 0, 64),
                'subject_type' => $type,
                'subject_id' => $id,
                'warehouse_id' => $warehouseId !== null && $warehouseId !== '' ? (int) $warehouseId : null,
                'ref' => $ref !== null ? mb_substr((string) $ref, 0, 192) : null,
                'before' => self::json($data['before'] ?? null),
                'after' => self::json($data['after'] ?? null),
                'meta' => self::json($data['meta'] ?? null),
                'ip' => $request?->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit log write failed (operation not affected): '.$e->getMessage(), ['action' => $action]);
        }
    }

    /** Only the attributes that changed between two snapshots: ['before' => …, 'after' => …]. */
    public static function diff(array $before, array $after, array $keys = []): array
    {
        $keys = $keys ?: array_unique(array_merge(array_keys($before), array_keys($after)));
        $b = [];
        $a = [];
        foreach ($keys as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ((is_numeric($old) && is_numeric($new)) ? abs((float) $old - (float) $new) > 1e-9 : $old !== $new) {
                $b[$key] = $old;
                $a[$key] = $new;
            }
        }

        return ['before' => $b, 'after' => $a];
    }

    /** For tests: forget the cached "table exists" answer. */
    public static function reset(): void
    {
        self::$ready = null;
    }

    private static function subject(Model|array|null $subject): array
    {
        if ($subject instanceof Model) {
            return [self::shortType($subject), $subject->getKey() !== null ? (int) $subject->getKey() : null];
        }
        if (is_array($subject)) {
            return [isset($subject[0]) ? (string) $subject[0] : null, isset($subject[1]) && $subject[1] !== null ? (int) $subject[1] : null];
        }

        return [null, null];
    }

    /** "App\Models\SaleReturn" → "sale_return". */
    private static function shortType(Model $model): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', class_basename($model)));
    }

    private static function json(mixed $value): ?string
    {
        if ($value === null || $value === []) {
            return null;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
