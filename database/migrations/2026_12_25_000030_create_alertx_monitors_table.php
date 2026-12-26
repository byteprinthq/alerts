<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The push address an uptime monitor gave for a server. It is called while the server runs.
        Schema::create('alertx_monitors', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->unsignedInteger('owner_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->text('secret');
            $table->string('host');
            $table->timestamp('called_at')->nullable();
            $table->boolean('good')->nullable();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alertx_monitors');
    }
};
