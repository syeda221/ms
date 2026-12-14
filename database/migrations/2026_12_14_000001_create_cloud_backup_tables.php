<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cloud_backup_connections')) {
            Schema::create('cloud_backup_connections', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('provider', 50)->default('google_drive');
                $table->string('google_email')->nullable()->index();
                $table->string('google_name')->nullable();
                $table->string('google_sub')->nullable()->index();
                $table->text('access_token')->nullable();
                $table->text('refresh_token')->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->string('drive_folder_id')->nullable();
                $table->boolean('auto_backup_enabled')->default(true);
                $table->string('backup_frequency', 30)->default('daily'); // hourly|daily|on_day_close
                $table->boolean('include_uploads')->default(false);
                $table->integer('retention_local_days')->default(7);
                $table->integer('retention_drive_count')->default(30);
                $table->string('backup_pin_hash')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('backup_logs')) {
            Schema::create('backup_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('connection_id')->nullable()->index();
                $table->string('file_name');
                $table->string('backup_type', 30)->default('manual'); // manual|scheduled|day_closing|pre_restore
                $table->string('storage_location', 30)->default('local_only'); // local_only|drive_synced
                $table->string('local_path')->nullable();
                $table->string('drive_file_id')->nullable()->index();
                $table->unsignedBigInteger('file_size_bytes')->default(0);
                $table->string('sha256_checksum', 64)->nullable();
                $table->integer('tables_count')->default(0);
                $table->integer('sales_count')->default(0);
                $table->integer('customers_count')->default(0);
                $table->string('status', 30)->default('created_local'); // created_local|uploading|uploaded|failed|restored
                $table->text('error_message')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_logs');
        Schema::dropIfExists('cloud_backup_connections');
    }
};
