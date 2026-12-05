<?php

/*
| Messages of the Excel course import (the check report).
*/
return [
    'unreadable' => 'The file could not be read; make sure it is a valid .xlsx workbook.',
    'too_many_rows' => 'The file has too many rows (at most 5000 per sheet).',
    'workbook_too_large' => 'The file content is too large.',
    'missing_column' => 'The column ":column" is missing from the header row.',
    'unknown_sheet' => 'The sheet ":sheet" was ignored; it is not part of the template.',
    'sheet_empty' => 'This sheet is required and needs at least one row.',
    'course_one_row' => 'The course sheet must have exactly one row.',
    'course_sheet_ignored' => 'The course sheet was ignored because this upload updates an existing course.',
    'nothing_to_import' => 'The file has no rows to import.',
    'draft_exists' => 'The course has an open draft version; publish or discard it first, because an import always creates a new draft.',
    'course_not_published' => 'The course is not published yet; edit its draft directly instead of importing.',
    'required' => 'The field ":column" is required.',
    'too_long' => 'The field ":column" is longer than :max characters.',
    'invalid_choice' => 'The value ":value" is not allowed in ":column". Allowed values: :options.',
    'invalid_number' => 'The field ":column" must be a positive whole number.',
    'invalid_course_code' => 'The course code must be 2 to 5 English letters or digits.',
    'course_code_taken' => 'The course code ":value" is already used.',
    'invalid_axis_code' => 'An axis code is a single English letter.',
    'invalid_color' => 'The colour is not valid (e.g. #2563EB) and was ignored.',
    'axis_name_kept' => 'The axis ":value" already exists; its name is not changed by an import.',
    'default_axes' => 'There is no axes sheet; the six default axes will be used.',
    'duplicate' => 'The value ":value" appears more than once in this sheet.',
    'unknown_reference' => 'The value ":value" in ":column" is not in the file or in the course.',
    'cannot_move' => '":value" already exists somewhere else; an import does not move content between divisions or units.',
    'one_outcome_per_axis' => 'A unit has only one outcome per axis.',
    'no_unit_outcome' => 'The unit :unit has no outcome on the axis ":value".',
    'change_summary' => 'Excel import #:id',
];
