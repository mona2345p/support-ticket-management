<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('active')->default(true);
        });

        Schema::table('model_has_roles', function (Blueprint $table) {
            $table->unique(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_unique');
        });
    }

    public function down(): void
    {
        Schema::table('model_has_roles', function (Blueprint $table) {
            $table->dropUnique('model_has_roles_model_id_model_type_unique');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('active');
        });
    }
};
