<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Машинный API: POST /api/v1/data-detection/analyze.
 *
 * Ключ, scope `prx451.analyze`, лимит и журнал — Controller_Prx150_Machine.
 * Два способа передать контент:
 *   - JSON `{"text": "...", "input_type"?, "language"?, "categories"?, "min_score"?}`;
 *   - multipart `file` (до 10 МиБ, UTF-8/ASCII/ISO-8859-1) + те же поля формой.
 * Ответ — `{status, input_type, input_length, found_count, details[], …}`.
 */
class Controller_Prx451_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Service_Prx451_Detector::SCOPE;

    public function after()
    {
        if (in_array($this->response->status(), [503, 504], TRUE)) $this->response->headers('Retry-After', '5');
        parent::after();
    }

    public function action_analyze(): void
    {
        if ($this->request->method() !== Request::POST)
        {
            $this->response->headers('Cache-Control', 'no-store');
            $this->response->headers('Allow', 'POST');
            $this->_json_response((new Prx451_Error('method_not_allowed', 405))->payload(), 405);
            return;
        }

        $this->respond(function () {
            $config = Service_Prx451_Detector::config();
            Service_Prx451_Detector::assert_request_size(
                (int) ($_SERVER['CONTENT_LENGTH'] ?? 0),
                (string) ini_get('post_max_size'),
                (int) $config['limits']['max_body_bytes']
            );

            $client_id = $this->principal()->id();

            if (isset($_FILES['file']))
            {
                $result = Service_Prx451_Detector::analyze_upload($_FILES['file'], (array) $this->request->post(), NULL, $client_id);
            }
            else
            {
                [$text, $options] = self::body((string) $this->request->body(), (string) $this->request->headers('Content-Type'), (array) $this->request->post());
                $result = Service_Prx451_Detector::analyze($text, $options, NULL, $client_id);
            }

            $this->_json_response($result, 200);
        });
    }

    /**
     * Текст и параметры из тела запроса: JSON-объект или обычная форма.
     *
     * @return array{0: string, 1: array}
     */
    public static function body(string $raw, string $content_type, array $post): array
    {
        if (stripos($content_type, 'application/json') !== FALSE OR ($post === [] AND $raw !== '' AND ltrim($raw)[0] === '{'))
        {
            $body = json_decode($raw, TRUE, 16);

            if ( ! is_array($body) OR array_is_list($body))
            {
                throw new Prx451_Error('invalid_json', 400);
            }

            // Строка JSON — всегда UTF-8: перекодировать её как ISO-8859-1 нельзя.
            unset($body['encoding']);
        }
        else
        {
            $body = $post;
        }

        if ( ! isset($body['text']) OR ! is_string($body['text']) OR $body['text'] === '')
        {
            throw new Prx451_Error('text_required', 400);
        }

        $text = $body['text'];
        unset($body['text']);

        return [$text, $body];
    }
}
