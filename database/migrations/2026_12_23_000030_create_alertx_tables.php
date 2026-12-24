<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where to. Without a server it belongs to the owner of the panel.
        Schema::create('alertx_places', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->nullable();
            // Who owned the server then. Somebody else's server does not write to these places.
            $table->unsignedInteger('owner_id')->nullable();
            // Whose place it is. Without access to the server, nothing is sent to it.
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('name', 60);
            $table->string('kind', 10);
            // Encrypted: whoever has the address of a webhook can write there.
            $table->text('secret')->nullable();
            $table->string('host', 190)->nullable();
            $table->string('language', 10);
            $table->string('zone', 60);
            $table->json('quiet')->nullable();
            $table->unsignedSmallInteger('together');
            $table->unsignedSmallInteger('most');
            $table->unsignedSmallInteger('failures');
            $table->string('note', 20)->nullable();
            $table->dateTime('paused_at')->nullable();
            $table->timestamps();
            $table->index('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        Schema::create('alertx_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->nullable();
            $table->string('kind', 20);
            $table->json('options');
            $table->boolean('again');
            $table->boolean('urgent');
            $table->boolean('on');
            $table->string('user_name');
            // What was before this is not news to it.
            $table->dateTime('armed_at');
            $table->timestamps();
            $table->index(['on', 'kind', 'server_id']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('alertx_rule_place', function (Blueprint $table): void {
            $table->unsignedBigInteger('rule_id');
            $table->unsignedBigInteger('place_id');
            $table->primary(['rule_id', 'place_id']);
            $table->foreign('rule_id')->references('id')->on('alertx_rules')->cascadeOnDelete();
            $table->foreign('place_id')->references('id')->on('alertx_places')->cascadeOnDelete();
        });
        // Every moment once, whoever sees it first.
        Schema::create('alertx_events', function (Blueprint $table): void {
            $table->string('mark', 120)->primary();
            $table->dateTime('at')->index();
        });
        // Messages: waiting, on their way, sent, failed. They are the history too.
        Schema::create('alertx_posts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('place_id');
            $table->unsignedInteger('server_id')->nullable();
            $table->unsignedInteger('owner_id')->nullable();
            $table->string('kind', 20);
            $table->boolean('good');
            $table->boolean('test');
            $table->boolean('urgent');
            $table->json('parts');
            $table->string('state', 10);
            $table->string('note', 20)->nullable();
            $table->unsignedSmallInteger('code')->nullable();
            $table->unsignedTinyInteger('tries');
            // The message at Zrzur, to bring its count up to date. Encrypted.
            $table->text('remote')->nullable();
            $table->boolean('dirty');
            $table->dateTime('due_at')->nullable();
            $table->dateTime('busy_at')->nullable();
            $table->dateTime('first_at');
            $table->dateTime('last_at');
            $table->dateTime('sent_at')->nullable();
            $table->index(['state', 'due_at']);
            $table->index(['dirty', 'due_at']);
            $table->index(['place_id', 'state', 'sent_at']);
            $table->index(['server_id', 'id']);
            $table->index('last_at');
            $table->foreign('place_id')->references('id')->on('alertx_places')->cascadeOnDelete();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        // What is over a limit, away or broken at the moment, for one alert.
        Schema::create('alertx_open', function (Blueprint $table): void {
            $table->unsignedBigInteger('rule_id');
            $table->string('about', 20);
            $table->unsignedBigInteger('since')->nullable();
            $table->boolean('active');
            $table->unsignedBigInteger('told')->nullable();
            $table->unsignedBigInteger('under')->nullable();
            $table->primary(['rule_id', 'about']);
            $table->foreign('rule_id')->references('id')->on('alertx_rules')->cascadeOnDelete();
        });
        // What was seen of a server the last time. A row is only written when something changed. Times are seconds since 1970.
        Schema::create('alertx_servers', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->string('state', 10)->nullable();
            $table->unsignedBigInteger('started')->nullable();
            $table->unsignedBigInteger('off_at')->nullable();
            $table->unsignedBigInteger('out_at')->nullable();
            $table->unsignedBigInteger('out_from')->nullable();
            $table->boolean('out_said');
            $table->unsignedBigInteger('on_at')->nullable();
            $table->string('bad', 10)->nullable();
            $table->unsignedBigInteger('bad_at')->nullable();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('alertx_nodes', function (Blueprint $table): void {
            $table->unsignedInteger('node_id')->primary();
            $table->unsignedBigInteger('seen')->nullable();
            $table->unsignedBigInteger('away')->nullable();
            $table->foreign('node_id')->references('id')->on('nodes')->cascadeOnDelete();
        });
        Schema::create('alertx_marks', function (Blueprint $table): void {
            $table->string('name', 20)->primary();
            $table->unsignedBigInteger('value');
        });
    }

    public function down(): void
    {
        foreach (['marks', 'nodes', 'servers', 'open', 'posts', 'events', 'rule_place', 'rules', 'places'] as $table) {
            Schema::dropIfExists("alertx_$table");
        }
    }
};
