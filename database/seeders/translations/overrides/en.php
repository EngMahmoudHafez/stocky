<?php

// New or reworded UI strings go here (key => text), not in a new migration.
// `php artisan translations:sync` (run by scripts/deploy.sh after migrate)
// applies them on every install; rows the client edited in the Translations
// screen (is_customized) are never overwritten.

return [
    'Product_Attributes' => 'Product attributes',
    'Product_Attributes_Hint' => 'Define what your products vary by: color, size, capacity, flavour, volume, weight… and the values of each. On the product screen you pick up to 3 attributes and the variants are built from them.',
    'Product_Attributes_Empty' => 'No attributes yet. Click "Add" to create the first one.',
    'Product_Attribute_BuiltIn' => 'Built-in',
    'Product_Attribute_Type' => 'Type',
    'Product_Attribute_Type_Select' => 'List of values',
    'Product_Attribute_Type_Color' => 'Colors',
    'Product_Attribute_No_Values' => 'No values yet',
    'Product_Attribute_Delete_Confirm' => 'Delete this attribute and all its values?',
    'Product_Attribute_Name' => 'Attribute name',
    'Product_Attribute_Name_En' => 'English name',
    'Product_Attribute_Name_Placeholder' => 'e.g. Capacity, Flavour, Volume',
    'Product_Attribute_Name_Required' => 'Enter the attribute name.',
    'Product_Attribute_Unit' => 'Unit',
    'Product_Attribute_Unit_Hint' => 'Optional: shown after the name, e.g. "ml" or "GB".',
    'Product_Attribute_Filterable' => 'Offer as a filter in the online store',
    'Product_Attribute_Values' => 'Values',
    'Product_Attribute_Values_Hint' => 'This order is the order shown everywhere. New values typed on the product screen are added here automatically.',
    'Product_Attribute_Value' => 'Value',
    'Product_Attribute_Value_Used' => 'Products and variants using this value (it can\'t be deleted)',
    'Product_Attribute_Add_Value' => 'Type a value and press Enter (or several, separated by commas)',
    'Product_Attribute_Products' => 'Products',
    'Move_Up' => 'Move up',
    'VariantDuplicate' => 'This variant already exists.',
    'Pos_matrix_title' => 'Pick a variant',
    'Pos_matrix_load_failed' => 'Could not load the variants',
    'Business_Type' => 'Business type',
    'Business_Type_Help' => 'Pick what the shop sells so the product screen shows only the fields it needs. This only shows or hides fields; no data is deleted.',
    'Business_Type_Clothing' => 'Clothing & shoes (size guide, material, season)',
    'Business_Type_Pharmacy' => 'Pharmacy (generic name, strength, prescription)',
    'Business_Type_Electronics' => 'Electronics & devices (warranty)',
    'Business_Type_Auto_Parts' => 'Auto parts (vehicle fitment)',
    'Pharmacy_Details' => 'Pharmacy details',
];
