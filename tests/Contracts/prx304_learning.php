<?php
/** Pure validation contract for generated employee question sets. */
define('SYSPATH', dirname(__DIR__, 2).'/system/');
require dirname(__DIR__, 2).'/application/classes/Prx/DomainError.php';
require dirname(__DIR__, 2).'/application/modules/prx304_learning/classes/Prx304/Error.php';
require dirname(__DIR__, 2).'/application/modules/prx304_learning/classes/Service/Prx304/QuestionSet.php';
$config = ['max_questions' => 50];
$options = Service_Prx304_QuestionSet::request_options(['question_count' => 2, 'difficulty' => 'hard'], $config);
if ($options !== ['question_count' => 2, 'difficulty' => 'hard']) throw new RuntimeException('request options normalization');
$result = Service_Prx304_QuestionSet::validate_result(['questions' => [
    ['question' => 'Что сделать?', 'options' => ['Сверить', 'Удалить', 'Игнорировать'], 'correct_option' => 1, 'explanation' => 'Так установлено в источнике.'],
    ['question' => 'Когда?', 'options' => ['Сразу', 'Позже', 'Завтра'], 'correct_option' => 2, 'answer' => 'Позже'],
]], 2);
if ($result['questions'][1]['answer'] !== 'Позже') throw new RuntimeException('answer mapping');
$cases = [
    [['questions' => []], 1],
    [['questions' => [['question' => 'Q', 'options' => ['A', 'B'], 'correct_option' => 4]]], 1],
    [['questions' => [['question' => 'Q', 'options' => ['A', 'A'], 'correct_option' => 1]]], 1],
];
foreach ($cases as [$invalid, $count]) {
    try { Service_Prx304_QuestionSet::validate_result($invalid, $count); throw new RuntimeException('invalid response accepted'); }
    catch (Prx304_Error $e) { if ($e->getMessage() !== 'generation_invalid') throw $e; }
}
foreach ([['question_count' => 0], ['question_count' => 51], ['difficulty' => 'expert']] as $invalid) {
    try { Service_Prx304_QuestionSet::request_options($invalid, $config); throw new RuntimeException('invalid request accepted'); }
    catch (Prx304_Error) {}
}
echo "prx304 question-set contract OK\n";
