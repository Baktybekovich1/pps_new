<?php

namespace App\Exception;

/**
 * Bilimtrack could not be asked, or did not answer as agreed. The reason is
 * for the log and never carries the code, the secret or the profile.
 */
class BilimtrackUnavailable extends \RuntimeException
{
}
