<?php
/**
 * Departments and academic cohorts, shared by the admin portal and the rep app.
 *
 * This is the ONLY place to change them. The admin frontend loads this list from
 * the API (action "meta.options") and the rep app shows the names, so edits here
 * show up everywhere automatically.
 *
 *  - The key on the left (e.g. 'FCIS') is the code saved in the database.
 *    Pick it once and don't change it afterwards: existing reps point to it.
 *  - 'name' is the full name shown in forms; 'short' is the tag in the table.
 *    Both can be renamed at any time.
 *  - To add one, add a new line with a new code.
 *  - Removing a code that reps still use won't break anything: those reps show
 *    the code with "(not listed)" until you edit them.
 */
return [
    'departments' => [
        'FCIS' => ['name' => 'Faculty of Computing & Information Systems', 'short' => 'Computing'],
        'SEAS' => ['name' => 'School of Engineering & Applied Sciences',    'short' => 'Engineering'],
        'WIBS' => ['name' => 'Wisconsin International Business School',     'short' => 'Business'],
        'NAH'  => ['name' => 'Department of Nursing & Allied Health',        'short' => 'Nursing'],
        'LAW'  => ['name' => 'Faculty of Law',                               'short' => 'Law'],
        // Add more departments the same way (code up to 20 characters).
    ],

    'cohorts' => [
        'L100' => ['name' => 'Level 100 (Year 1)', 'short' => 'Year 1'],
        'L200' => ['name' => 'Level 200 (Year 2)', 'short' => 'Year 2'],
        'L300' => ['name' => 'Level 300 (Year 3)', 'short' => 'Year 3'],
        'L400' => ['name' => 'Level 400 (Year 4)', 'short' => 'Year 4'],
        'PG'   => ['name' => 'Postgraduate Lead',  'short' => 'Postgrad'],

        // Add more cohorts the same way: a new code (up to 20 letters, numbers,
        // dashes or underscores) => full name + short tag. There is no limit
        // on how many. Examples:
        // 'L500'    => ['name' => 'Level 500 (Year 5)',      'short' => 'Year 5'],
        // 'DIP1'    => ['name' => 'Diploma Year 1',          'short' => 'Diploma 1'],
        // 'TOPUP'   => ['name' => 'Top-up Degree',           'short' => 'Top-up'],
        // 'WKND300' => ['name' => 'Weekend Level 300',       'short' => 'Wknd Yr 3'],
        // 'MSC1'    => ['name' => 'MSc Year 1',              'short' => 'MSc 1'],
    ],
];
