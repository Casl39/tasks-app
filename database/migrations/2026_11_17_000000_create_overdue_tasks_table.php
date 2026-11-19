<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overdue_tasks', function (Blueprint $table) {
            $table->id();
            // unique: одна задача попадает в таблицу один раз
            $table->foreignId('task_id')->unique()->constrained()->cascadeOnDelete();
            $table->dateTime('deadline');
            $table->timestamps(); // created_at = когда запись сделал воркер очереди
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overdue_tasks');
    }
};
