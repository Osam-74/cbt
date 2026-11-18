<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** A backup file (or the data going into one) cannot be used. The message is written for a school office. */
final class FormatError extends \RuntimeException {
}
