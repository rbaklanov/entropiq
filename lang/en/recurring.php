<?php

return [
    'title' => 'Recurring transactions',
    'nav_link' => 'Recurring',
    'add' => 'Create rule',
    'edit' => 'Edit rule',

    'no_rules' => 'You have no recurring transactions.',
    'no_rules_cta' => 'Create a rule and transactions will be added on the right day by themselves.',

    'created' => 'Rule created.',
    'updated' => 'Rule updated.',
    'deleted' => 'Rule deleted.',
    'activated' => 'Rule resumed.',
    'deactivated' => 'Rule paused.',

    'processed' => ':count transaction(s) created by rules.',

    'next_run' => 'Next: :date',
    'paused' => 'Paused',
    'pause' => 'Pause',
    'resume' => 'Resume',
    'interval' => 'Repeat',
    'start_date' => 'First transaction',
    'next_run_date' => 'Next transaction',
    'start_date_hint' => 'If the date is today or earlier, transactions for past dates are added at once.',
    'anchor_hint' => 'If a month has no such day, the transaction goes on the last day of the month.',
    'delete' => 'Delete rule',
    'delete_confirm' => 'Delete the rule? Transactions already created will stay.',
    'resume_hint' => 'Transactions missed while paused are not created.',
    'free_limit_note' => 'On the free plan, transactions from rules are added until the limit of :limit transactions a month is reached. Beyond it they are skipped.',

    'created_by_rule' => 'This transaction was created by a recurring rule.',
    'edit_rule_link' => 'Edit rule',
];
