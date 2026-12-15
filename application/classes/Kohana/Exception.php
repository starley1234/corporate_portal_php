<?php defined('SYSPATH') OR die('No direct script access.');

/** Production-safe exception response; never render the diagnostic Kohana view. */
class Kohana_Exception extends Kohana_Kohana_Exception
{
    public static function response($e)
    {
        if (Kohana::$environment !== Kohana::PRODUCTION)
        {
            return parent::response($e);
        }

        $response = Response::factory()
            ->status(500)
            ->headers('Content-Type', 'text/plain; charset='.Kohana::$charset)
            ->headers('Cache-Control', 'no-store, no-cache, must-revalidate');

        return $response->body('Internal Server Error');
    }
}
