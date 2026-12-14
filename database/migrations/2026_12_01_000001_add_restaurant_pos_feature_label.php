<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('appcfg.feature_labels')->updateOrInsert(
            ['feature_code' => 'RESTAURANT_POS_ENABLED'],
            [
                'label_es' => 'POS Restaurante',
                'description' => 'Habilita pedidos por mesa, comandas de cocina, caja y checkout del flujo POS restaurante.',
                'status' => 1,
                'category_key' => 'restaurant',
                'category_label' => 'Restaurante',
                'category_order' => 1,
            ]
        );
    }

    public function down(): void
    {
        DB::table('appcfg.feature_labels')
            ->where('feature_code', 'RESTAURANT_POS_ENABLED')
            ->delete();
    }
};
