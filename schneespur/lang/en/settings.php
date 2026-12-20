<?php

return [
    // Company & Location
    'company_title'              => 'Company & Location',
    'company_description'        => 'Manage company address, geocoding, and contact details.',
    'company_name'               => 'Company Name',
    'company_street'             => 'Street & Number',
    'company_zip'                => 'Postal Code',
    'company_city'               => 'City',
    'company_state'              => 'State / Province',
    'company_phone'              => 'Phone',
    'company_email'              => 'Email',
    'company_lat'                => 'Latitude',
    'company_lon'                => 'Longitude',
    'company_geocode_success'    => 'Address resolved successfully.',
    'company_geocode_fail'       => 'Address could not be resolved. Please check street, postal code and city.',
    'company_geocode_manual_hint' => 'Coordinates are determined automatically from the address.',

    // Data Protection Officer
    'dpo_title'                  => 'Data Protection Officer',
    'dpo_help'                   => 'Contact details of the data protection officer or responsible person for data protection inquiries (GDPR Art. 37). This information is displayed in the privacy notice for drivers.',
    'dpo_contact'                => 'Name / Contact Person',
    'dpo_contact_placeholder'    => 'e.g. John Smith or Privacy Corp.',
    'dpo_email'                  => 'Email',

    // Season period
    'season_title'               => 'Season Period',
    'season_from'                => 'Season Start',
    'season_to'                  => 'Season End',
    'season_help'                => 'Defines the active winter service period (e.g. November–March).',

    // Alert thresholds
    'billing_title'              => 'Billing',
    'billing_increment'          => 'Billing increment for hourly prices',
    'billing_increment_exact'    => 'To the minute',
    'billing_increment_step'     => 'Per started :minutes minutes',
    'report_show_amounts'        => 'Show amounts on the collective report',
    'report_show_amounts_help'   => 'The collective report goes to the customer. When switched on, it carries the total of jobs and flat rates for the period — in every rendering of that report: the admin download, the per-site report, the PDF download in the customer portal and the PDF attached to the report mail. The internal report and the CSV export always show amounts.',
    'billing_increment_help'     => 'Applies to sites priced per hour. The increment is stored with the amount on each job; changing it affects future jobs only.',
    'alert_title'                => 'Alert Thresholds',
    'alert_overdue_hours'        => 'Overdue After (hours)',
    'alert_overdue_hours_help'   => 'Jobs open longer than this number of hours are flagged as overdue.',

    // Locale
    'locale_title'               => 'Language & Format',
    'locale_default'             => 'Default Language',
    'locale_help'                => 'Sets the display language and date format.',
    'timezone_label'             => 'Time zone',
    'timezone_help'              => 'Decides the time in which jobs are entered and shown. Storage stays in UTC either way.',
    'timezone_invalid'           => 'The selected time zone is not a valid identifier.',
    'brand_label'                => 'Product name',
    'brand_help'                 => 'The name this software appears under in the interface, the PWA and outgoing email. Derived from the install language (German → Schneespur, otherwise Wintertrace) and changeable here.',

    // Data retention
    'retention_title'            => 'Data Retention',
    'retention_description'      => 'Configure retention period and automatic deletion.',
    'retention_years'            => 'Retention Period (years)',
    'retention_years_help'       => 'Service records and finished shifts with their breaks are kept for at least this duration. Before shortening it, check your own obligations for working-time records and tax, and export first if needed.',
    'retention_years_minimum_warning' => 'The legal minimum retention period is :min years.',
    'retention_auto_delete'      => 'Automatic Deletion',
    'retention_auto_delete_help' => 'When enabled, service records and finished shifts without jobs, including their breaks, are automatically deleted after the retention period expires.',
    'retention_legal_notice'     => 'Note: Traffic safety obligation records are subject to statutory retention periods. Ensure the chosen period meets legal requirements.',

    // Buttons
    'button_save'                => 'Save Settings',
    'drivers_title' => 'Drivers',
    'driver_object_restriction' => 'Drivers see only sites assigned to them',
    'driver_object_restriction_help' => 'When on, a driver only sees the sites assigned to them on the site form. New drivers see nothing at first. Drivers with “sees all sites” and admins still see everything.',
    'driver_object_restriction_confirm' => '{1} :count site has no driver yet. After saving, no driver will see it.|[2,*] :count sites have no driver yet. After saving, no driver will see them.',
    'breaks_title' => 'Driver breaks',
    'break_reminder_hours' => 'Remind drivers after this many hours without a break',
    'break_reminder_hours_help' => 'In steps of 0.25 hours. Leave empty to turn reminders off. The clock starts with the shift and starts over after every break. The reminder shows while the driver has the app open. If rest or meal break requirements apply to your crew, pick a slightly lower value so drivers have time to finish the job they are on.',
    'paid_break_max_minutes' => 'Count breaks of up to this many minutes as working time',
    'paid_break_max_minutes_help' => 'Leave empty or enter 0 to deduct every break. Longer breaks are deducted in full. Changes apply to shifts that start afterwards.',
];
