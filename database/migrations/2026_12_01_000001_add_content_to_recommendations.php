<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommendations', fn (Blueprint $t) => $t->json('content_json')->nullable()->after('proposal_json'));
    }

    public function down(): void
    {
        Schema::table('recommendations', fn (Blueprint $t) => $t->dropColumn('content_json'));
    }
};
