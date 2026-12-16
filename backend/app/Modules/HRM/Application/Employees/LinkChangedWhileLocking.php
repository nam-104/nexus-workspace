<?php

namespace App\Modules\HRM\Application\Employees;

use RuntimeException;

/**
 * The member linked to an employee changed between the moment it was read and the moment the employee row was locked.
 * Thrown inside the transaction of a status change so that it rolls back and starts again; never reaches a caller.
 */
final class LinkChangedWhileLocking extends RuntimeException {}
