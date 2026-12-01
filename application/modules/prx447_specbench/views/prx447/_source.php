<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Выбор этапа-источника для форм «Шаблон» (OCR или LLM) и «LLM» (только OCR).
 * Переменные: $ready (готовые этапы-источники), $label, $empty (подсказка,
 * когда источников нет), $required.
 */
?>
<label class="block"><span class="prx-label"><?php echo HTML::chars($label); ?></span>
<?php if ( ! $ready): ?>
    <select name="source_stage_id" class="prx-input mt-1 w-full" disabled><option value=""><?php echo HTML::chars($empty); ?></option></select>
<?php else: ?>
    <select name="source_stage_id" class="prx-input mt-1 w-full"<?php echo $required ? ' required' : ''; ?>>
<?php foreach (array_reverse($ready) as $s): ?>
        <option value="<?php echo (int) $s['id']; ?>">#<?php echo (int) $s['id'].' · '.HTML::chars((string) $s['label']); ?></option>
<?php endforeach; ?>
    </select>
<?php endif; ?>
</label>
