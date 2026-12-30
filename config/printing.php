<?php

/*
 * Printing machines. The key is stored with every allocation: never rename a key that has been used.
 *  - max_width_ft: widest print the machine takes
 *  - media: DesignTask::MEDIA_TYPES keys the machine normally prints. Only a suggestion for the
 *    Printing Manager (a warning, never a block); change the lists here.
 *  - active: false = not available for allocation
 */
return [
    'machines' => [
        'grando_solvent' => [
            'name' => 'Grando Solvent', 'max_width_ft' => 10, 'rip' => 'UltraPrint', 'active' => true,
            'media' => ['frontlit_flex', 'backlit_flex', 'nonlit_blackback_flex', 'nonlit_whiteback_flex', 'reflective_flex'],
        ],
        'xenons_eco_solvent' => [
            'name' => 'Xenons Eco-Solvent', 'max_width_ft' => 6, 'rip' => 'MainTop DTP V6.1 Pro', 'active' => true,
            'media' => ['vinyl', 'one_way_vision', 'reflective_vinyl', 'plotter_vinyl', 'lamination_film', 'matt_finish_vinyl', 'glossy_finish_vinyl', 'frontlit_flex', 'backlit_flex'],
        ],
        'hp_latex_570' => [
            'name' => 'HP Latex 570', 'max_width_ft' => 5.33, 'rip' => 'ONYX', 'active' => true,
            'media' => ['vinyl', 'one_way_vision', 'reflective_vinyl', 'matt_finish_vinyl', 'glossy_finish_vinyl', 'fabric_nonlit', 'fabric_frontlit', 'backlit_flex'],
        ],
    ],

    /*
     * Flex Ready Deadline at the final approval (DeadlinePlanner): only dates the machines can keep are offered.
     *  - break_hours: taken off every shift for lunch, breaks, roll changing, cutting, wrapping and cleaning
     *  - days: how far ahead a deadline can be
     *  - preferred: vertical => machine that prints its jobs whenever it can
     *  - enabled: false = any future date, as before
     */
    'planning' => [
        'enabled' => (bool) env('DEADLINE_PLANNER', true),
        'break_hours' => 1.5,
        'days' => 60,
        'preferred' => ['roadshow' => 'grando_solvent'],
    ],

    /* Weekly timings until the Printing Manager saves others: [Printing Operator 1, Printing Operator 2]; null = closed. */
    'default_shifts' => [
        'mon' => [['07:00', '15:00'], ['15:00', '23:00']],
        'tue' => [['07:00', '15:00'], ['15:00', '23:00']],
        'wed' => [['07:00', '15:00'], ['15:00', '23:00']],
        'thu' => [['07:00', '15:00'], ['15:00', '23:00']],
        'fri' => [['07:00', '15:00'], ['15:00', '23:00']],
        'sat' => [null, null],
        'sun' => [null, null],
    ],
];
