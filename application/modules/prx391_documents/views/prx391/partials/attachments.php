<?php defined('SYSPATH') or die('No direct script access.');
$files = $doc['message']['files'] ?? [];
$total_text = $doc['message']['text'] ?? NULL;
$texts = [];
foreach ($doc['message']['texts'] ?? [] as $row) $texts[(int) $row['file_id']] = $row;
// У одиночного файла показываем последний текст конверта, как раньше.
if (count($files) === 1 && $total_text) $texts = [(int) $files[0]['file_id'] => $total_text];
?>

            <section class="prx-card">
                <h2 class="text-base font-semibold text-gray-900 dark:text-white"><i class="fas fa-paperclip mr-2 text-blue-500"></i>Вложения и текст<?php if (count($files) > 1): ?> · <?php echo count($files); ?><?php endif; ?></h2>
                <?php if ($files): ?>
                    <?php if (count($files) > 1): ?>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Все файлы одного письма. ИИ-разбор читает их вместе<?php if ($total_text && $total_text['files_ready'] < $total_text['files_total']): ?>; текст распознан в <?php echo (int) $total_text['files_ready']; ?> из <?php echo (int) $total_text['files_total']; ?><?php endif; ?>.</p>
                    <?php endif; ?>
                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-800">
                        <?php foreach ($files as $file): $text = $texts[(int) $file['file_id']] ?? NULL; ?>
                            <li class="py-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="min-w-0">
                                        <span class="block truncate text-sm font-semibold"><i class="fas fa-file-pdf mr-1 text-red-500"></i><?php echo HTML::chars($file['filename']); ?></span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400"><?php echo HTML::chars($file['mime']); ?> · <?php echo number_format((int) $file['size_bytes'] / 1024, 0, ',', ' '); ?> КБ<?php if ( ! $text): ?> · текст не распознан<?php endif; ?></span>
                                    </div>
                                    <a class="prx-btn-secondary prx-btn-sm" href="/prx391_documents/file/<?php echo (int) $file['file_id']; ?>"><i class="fas fa-download"></i>Скачать PDF</a>
                                </div>
                                <?php if ($text): ?>
                                    <details class="mt-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                        <summary class="cursor-pointer text-sm font-semibold text-gray-800 dark:text-gray-100">Распознанный текст · <?php echo (int) $text['chars']; ?> символов · <?php echo HTML::chars($text['engine']); ?></summary>
                                        <pre class="mt-3 max-h-[360px] overflow-auto whitespace-pre-wrap break-words rounded bg-gray-50 p-3 text-xs leading-relaxed text-gray-700 dark:bg-gray-900 dark:text-gray-200"><?php echo HTML::chars($text['text']); ?></pre>
                                    </details>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div class="prx-empty mt-3"><div class="prx-empty-text">Вложений нет — документ создан вручную.</div></div>
                <?php endif; ?>
            </section>
