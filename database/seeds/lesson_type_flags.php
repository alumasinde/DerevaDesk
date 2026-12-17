<?php
// Rule flags per lesson type code. The seeder updates these in place, so the
// values here are the truth, not editable in the platform lookups screen.
// See docs/12-lessons-and-fleet.md#lesson-types-and-course-plans.
return [
    'theory' => ['needs_vehicle' => 0, 'needs_pdl' => 0, 'counts_toward_course' => 1],
    'yard' => ['needs_vehicle' => 1, 'needs_pdl' => 0, 'counts_toward_course' => 1],
    'practical' => ['needs_vehicle' => 1, 'needs_pdl' => 1, 'counts_toward_course' => 1],
    'mock_test' => ['needs_vehicle' => 1, 'needs_pdl' => 1, 'counts_toward_course' => 0],
];
