<?php defined('SYSPATH') or die('No direct script access.'); ?>
<div class="space-y-6">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Обучение', '/prx304_learning'], ['Генерация тестов']],
        'title' => 'Генерация тестовых вопросов',
        'pill' => ['API', 'fa-graduation-cap'],
        'lead' => 'Создавайте проверяемые черновики вопросов из учебных материалов.',
    ]); ?>
    <section class="prx-card prx-prose">
        <h2 class="prx-h2">Интеграционный API</h2>
        <p><code>POST /api/v1/learning-question-sets</code> — JSON с <code>source_text</code> или multipart-файл PDF/DOCX. Машинный ключ должен иметь scope <code>prx304.generate</code>. Ответ асинхронный: <code>202</code> и <code>job_id</code>.</p>
        <p><code>GET /api/v1/learning-question-sets/{job_id}</code> — опрос статуса и готового набора вопросов.</p>
        <p>Сканированные PDF распознаются через настроенный OCR на worker. Ответы модели — черновик: проверьте корректность до назначения сотрудникам.</p>
    </section>
</div>
