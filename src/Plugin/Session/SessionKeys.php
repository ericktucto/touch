<?php

namespace Touch\Plugin\Session;

/**
 * The keys that Touch keeps in the session, apart from the ones of Mezzio.
 *
 * @internal
 */
final class SessionKeys
{
    public const string CSRF_TOKEN = '_csrf_token';

    /** The flash messages of the forms. */
    public const string FORM_FLASH = '_touch_form';

    /** The message of FORM_FLASH with the previous form. */
    public const string PREVIOUS_FORM = 'form';
}
