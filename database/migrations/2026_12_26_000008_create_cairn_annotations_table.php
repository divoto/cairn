<?php

declare(strict_types=1);

use Divoto\Cairn\Support\Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Marks on the overview chart: a deploy, a campaign, an outage.
 *
 * Written by the application's own people and never by a visitor, so it holds
 * no visitor hash and has no retention window.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->schema()->create(Tables::annotations(), function (Blueprint $table): void {
            $table->id();

            $table->string('label', 120);

            $table->dateTime('annotated_at');

            // Empty for one that belongs to the whole installation.
            $table->string('tenant_id', 64)->default('');

            $table->index(['tenant_id', 'annotated_at']);
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists(Tables::annotations());
    }

    private function schema(): Builder
    {
        return Schema::connection(Tables::connection());
    }
};
