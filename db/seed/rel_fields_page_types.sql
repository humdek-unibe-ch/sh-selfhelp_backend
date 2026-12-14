-- TPF Workbench seed: table `rel_fields_page_types`. One statement, one row per line, ids fixed.
INSERT INTO `rel_fields_page_types` (`id_page_types`, `id_fields`, `default_value`, `help`, `title`) VALUES
(2, 22, '', 'The title of the page. This field is used as\n - HTML title of the page\n - Menu name in the header', 'Page title'),
(2, 106, NULL, 'A short description of the research project. This field will be used as `meta:description` in the HTML header. Some services use this tag to provide the user with information on the webpage (e.g. automatic link-replacement in messaging tools on smartphones use this description.)', 'Page description'),
(2, 174, '', 'The icon which will be used for menus. For mobile icons use prefix `mobile-`', 'Page icon'),
(3, 22, '', 'The title of the page. This field is used as\n - HTML title of the page\n - Menu name in the header', 'Page title'),
(3, 106, NULL, 'A short description of the research project. This field will be used as `meta:description` in the HTML header. Some services use this tag to provide the user with information on the webpage (e.g. automatic link-replacement in messaging tools on smartphones use this description.)', 'Page description'),
(3, 174, '', 'The icon which will be used for menus. For mobile icons use prefix `mobile-`', 'Page icon'),
(6, 22, NULL, 'Page title', 'Page title'),
(6, 106, NULL, 'Page description', 'Page description'),
(10, 22, NULL, 'Page title', 'Page title'),
(10, 106, NULL, 'Page description', 'Page description'),
(10, 193, NULL, 'Enter your own CSS rules in this field to customize the appearance of your pages, elements, or components. Any CSS classes or styles you define here will be automatically loaded on your site. You can then use the class names you define in your content, layouts, or widgets.', 'Custom CSS'),
(12, 22, NULL, 'Page title', ''),
(12, 106, NULL, 'Page description', ''),
(12, 236, NULL, 'Default language for the CMS system', ''),
(12, 237, '0', 'Allow anonymous users to access the system', ''),
(12, 238, NULL, 'Firebase configuration in JSON format', ''),
(12, 239, 'Europe/Zurich', 'Default timezone for the CMS system', '');
