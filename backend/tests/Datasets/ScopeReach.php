<?php

// What each kind of person reaches on the employees and departments of ScopeFixtures::world(), typed by hand. Used by
// the filter tests (tests/Schema/DataScopeTest.php) and by the list endpoints (tests/Auth/ScopedListsTest.php).
// Columns: the employee the person is (code, or null: not linked to an employee), what they hold (a scope for both
// "view" permissions, an array of grants, or null for nothing), the employee codes and the department codes reached.

dataset('scope reach', [
    'TENANT, whoever they are' => ['E-loose', 'TENANT', ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'TENANT without an employee' => [null, 'TENANT', ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'DEPARTMENT in a middle level' => ['E-north', 'DEPARTMENT', ['E-field', 'E-north'], ['FIELD', 'NORTH']],
    'DEPARTMENT in a branch (a colleague too)' => ['E-sales1', 'DEPARTMENT', ['E-field', 'E-north', 'E-sales1', 'E-sales2'], ['FIELD', 'NORTH', 'SALES']],
    'DEPARTMENT at the top: all but the one without a department' => ['E-hq', 'DEPARTMENT', ['E-field', 'E-hq', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'DEPARTMENT in a leaf' => ['E-support', 'DEPARTMENT', ['E-support'], ['SUPPORT']],
    'DEPARTMENT without a department' => ['E-loose', 'DEPARTMENT', [], []],
    'DEPARTMENT without an employee' => [null, 'DEPARTMENT', [], []],
    'OWN: the row of the employee; the department of the employee' => ['E-north', 'OWN', ['E-north'], ['NORTH']],
    'OWN without a department: the row only' => ['E-loose', 'OWN', ['E-loose'], []],
    'OWN without an employee' => [null, 'OWN', [], []],
    'nothing granted' => ['E-hq', null, [], []],
    'the other permissions of the module do not count' => ['E-hq', ['employee.update' => 'TENANT', 'department.update' => 'TENANT'], [], []],
    'each permission has its own scope: employees by TENANT, departments by OWN' => ['E-north', ['employee.view' => 'TENANT', 'department.view' => 'OWN'], ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['NORTH']],
]);
