<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ReleaseSchemaGuard
{
    /** @var array<int, array{0:string,1:string,2:string,3:bool}> */
    public const RELATIONS = [
        ['resources', 'course_id', 'courses', true],
        ['class_bookings', 'order_id', 'orders', true],
        ['discussion_registrations', 'order_id', 'orders', true],
    ];

    public static function isConstraintDriver(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public static function constraintName(string $table, string $column): string
    {
        return $table.'_'.$column.'_foreign';
    }

    public static function hasForeignKey(string $table, string $name): bool
    {
        if (! self::isConstraintDriver()) {
            return false;
        }
        $row = DB::selectOne(
            "select count(*) as c from information_schema.TABLE_CONSTRAINTS where CONSTRAINT_SCHEMA = ? and TABLE_NAME = ? and CONSTRAINT_NAME = ? and CONSTRAINT_TYPE = 'FOREIGN KEY'",
            [DB::connection()->getDatabaseName(), $table, $name]
        );

        return (int) ($row->c ?? 0) > 0;
    }

    public static function ensureForeignKeys(): void
    {
        if (! self::isConstraintDriver()) {
            return;
        }

        foreach (self::RELATIONS as [$table, $column, $target, $nullable]) {
            $name = self::constraintName($table, $column);
            if (self::hasForeignKey($table, $name)) {
                continue;
            }

            $orphans = DB::table($table)
                ->whereNotNull($column)
                ->whereNotIn($column, DB::table($target)->select('id'))
                ->count();
            if ($orphans > 0) {
                throw new RuntimeException(
                    "Cannot add required foreign key {$name}: {$orphans} orphan row(s) exist in {$table}.{$column}. ".
                    "Repair them first, for example: UPDATE {$table} SET {$column} = NULL WHERE {$column} IS NOT NULL AND {$column} NOT IN (SELECT id FROM {$target});"
                );
            }

            try {
                Schema::table($table, function (Blueprint $blueprint) use ($column, $target, $name, $nullable) {
                    $foreign = $blueprint->foreign($column, $name)->references('id')->on($target);
                    $nullable ? $foreign->nullOnDelete() : $foreign->restrictOnDelete();
                });
            } catch (Throwable $e) {
                throw new RuntimeException("Failed to add required foreign key {$name}: ".$e->getMessage(), 0, $e);
            }

            if (! self::hasForeignKey($table, $name)) {
                throw new RuntimeException("Required foreign key {$name} was not installed.");
            }
        }
    }

    public static function dropForeignKeys(): void
    {
        if (! self::isConstraintDriver()) {
            return;
        }
        foreach (self::RELATIONS as [$table, $column]) {
            $name = self::constraintName($table, $column);
            if (self::hasForeignKey($table, $name)) {
                Schema::table($table, function (Blueprint $blueprint) use ($name) {
                    $blueprint->dropForeign($name);
                });
            }
        }
    }
}
