<?php

namespace App\Services;

/**
 * A backup step that failed for a reason the operator can act on. The message is
 * written for the destination card: translated, and free of credentials.
 */
class BackupFailed extends \RuntimeException {}
