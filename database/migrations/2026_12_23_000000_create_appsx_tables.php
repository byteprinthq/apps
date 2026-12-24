<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appsx_apps', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('server_id')->unique();
            $table->string('address', 500)->nullable();
            $table->string('branch', 200)->default('');
            $table->string('folder', 200)->default('');
            $table->string('username', 100)->default('');
            $table->text('token')->nullable();
            $table->string('auto', 8)->default('off');
            $table->unsignedInteger('every')->default(60);
            $table->string('hook', 40)->nullable()->unique();
            $table->text('secret')->nullable();
            $table->boolean('paused')->default(false);
            $table->unsignedInteger('auto_user')->nullable();
            $table->unsignedBigInteger('checked')->default(0);
            $table->string('commit', 64)->default('');
            $table->longText('manifest')->nullable();
            $table->text('history')->nullable();
            $table->text('watch')->nullable();
        });
        Schema::create('appsx_jobs', function (Blueprint $table): void {
            $table->increments('id');
            $table->char('uuid', 36)->unique();
            $table->unsignedInteger('server_id')->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('kind', 12);
            $table->string('state', 8)->default('running');
            $table->longText('data');
            $table->unsignedBigInteger('touched');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appsx_jobs');
        Schema::dropIfExists('appsx_apps');
    }
};
