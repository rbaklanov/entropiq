<?php

return [
    'title' => 'My categories',
    'settings_hint' => 'Your own categories inside the standard ones',
    'add' => 'Add',
    'add_own' => 'Own category',
    'create_title' => 'New category',
    'edit_title' => 'Category',

    'empty' => 'You have no categories of your own yet.',
    'empty_cta' => 'For example, "Coffee to go" in "Dining out" or "Mortgage" in "Housing".',

    'name' => 'Name',
    'name_placeholder' => 'For example, Coffee to go',
    'name_placeholder_income' => 'For example, Cashback',
    'parent' => 'Belongs to',
    'parent_hint' => 'Inflation for this category follows the Rosstat index of the chosen standard category.',
    'icon' => 'Icon',
    'inside' => 'in ":parent"',
    'transactions_count' => '{0} no transactions|{1} :count transaction|[2,*] :count transactions',

    'limit_used' => ':used of :limit used.',
    'limit_free' => 'The free plan allows :free own categories, Premium allows :premium.',
    'limit_reached' => 'You have reached the limit of own categories.',
    'upgrade' => 'Get Premium',

    'created' => 'Category added.',
    'updated' => 'Saved.',
    'deleted' => 'Category deleted, its transactions moved to ":parent".',
    'delete' => 'Delete category',
    'delete_confirm' => 'Delete the category? Its transactions and repeats will move to ":parent".',

    'validation' => [
        'name_required' => 'Enter a name.',
        'name_taken' => 'A category with this name already exists.',
        'parent_required' => 'Choose the category it belongs to.',
        'icon_required' => 'Choose an icon.',
    ],
];
