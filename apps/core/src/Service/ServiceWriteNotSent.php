<?php
namespace App\Service;

/** Only thrown before the ERP write call; retry cannot repeat an earlier send. */
final class ServiceWriteNotSent extends \InvalidArgumentException {}
