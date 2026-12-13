-- =============================================================================
-- Site Benny's — Données de départ (exécutées une fois par l'assistant)
-- Tout est modifiable ensuite depuis les Réglages.
-- =============================================================================

-- -----------------------------------------------------------------------------
-- Réglages généraux
-- -----------------------------------------------------------------------------
INSERT INTO settings (setting_key, setting_value, updated_at) VALUES
('install_locked',               '0',  NOW()),
('schema_version',               '4',  NOW()),
('radio_frequency',              '',   NOW()),
('garage_poll_seconds',          '5',  NOW()),
('garage_direction_to_high_rank','1', NOW()),
('pause_timeout_minutes',        '10', NOW()),
('daily_quota_minutes',          '90', NOW()),
('quota_malus_enabled',          '0',  NOW()),
('quota_malus_amount',           '0',  NOW()),
('departure_fired_pay_week',     '1',  NOW()),
('departure_resigned_pay_week',  '1',  NOW()),
('warning_inactive_after_days',  '30', NOW()),
('warning_dismissal_threshold',  '3',  NOW()),
('starting_balance',             '0',  NOW()),
('logo_light_url',               '',   NOW()),
('logo_dark_url',                '',   NOW());

-- -----------------------------------------------------------------------------
-- Pôles
-- -----------------------------------------------------------------------------
INSERT INTO poles (id, name, color, position, is_direction, created_at) VALUES
(1, 'Direction', '#b91c1c', 1, 1, NOW()),
(2, 'Employés',  '#2563eb', 2, 0, NOW());

-- -----------------------------------------------------------------------------
-- Niveaux de plafond
-- -----------------------------------------------------------------------------
INSERT INTO salary_levels (id, name, position, created_at) VALUES
(1, 'Patron',    1, NOW()),
(2, 'Co-Patron', 2, NOW()),
(3, 'Employés',  3, NOW());

-- -----------------------------------------------------------------------------
-- Grades (position 1 = le plus haut)
-- Prime fixe : Patron, Co-Patron, Manager, Responsable (non soumis au créneau).
-- Prime variable : quota 10 h 30 (630 min) pour tous.
-- -----------------------------------------------------------------------------
INSERT INTO grades (id, name, color, position, pole_id, salary_level_id, pay_mode, quota_minutes, base_amount, rate_per_hour, subject_to_slot, is_external, created_at) VALUES
(1,  'Patron',          '#7f1d1d', 1,  1, 1, 'fixed',    630, 0,     0,    0, 0, NOW()),
(2,  'Co-Patron',       '#b91c1c', 2,  1, 2, 'fixed',    630, 0,     0,    0, 0, NOW()),
(3,  'Manager',         '#c2410c', 3,  1, 3, 'fixed',    630, 0,     0,    0, 0, NOW()),
(4,  'Responsable',     '#d97706', 4,  1, 3, 'fixed',    630, 0,     0,    0, 0, NOW()),
(5,  'Chef Mécano',     '#7c3aed', 5,  2, 3, 'variable', 630, 55000, 3000, 1, 0, NOW()),
(6,  'Mécano Expert',   '#4f46e5', 6,  2, 3, 'variable', 630, 55000, 3000, 1, 0, NOW()),
(7,  'Mécano Confirmé', '#2563eb', 7,  2, 3, 'variable', 630, 50000, 2750, 1, 0, NOW()),
(8,  'Mécano',          '#0891b2', 8,  2, 3, 'variable', 630, 45000, 2500, 1, 0, NOW()),
(9,  'Apprenti',        '#059669', 9,  2, 3, 'variable', 630, 40000, 2250, 1, 0, NOW()),
(10, 'Recrue',          '#65a30d', 10, 2, 3, 'variable', 630, 35000, 2000, 1, 0, NOW()),
(11, 'Staff serveur',   '#475569', 11, NULL, NULL, 'fixed', 0, 0, 0, 0, 1, NOW()),
(12, 'Développeur',     '#334155', 12, NULL, NULL, 'fixed', 0, 0, 0, 0, 1, NOW());

-- -----------------------------------------------------------------------------
-- Catalogue des permissions (page.action)
-- has_scope = 0 : permission oui/non (portée « rien » ou « tout »).
-- -----------------------------------------------------------------------------
INSERT INTO permissions (permission_key, page, label, has_scope, position) VALUES
('garage.view',                'garage',   'Voir la page Garage',                                   0, 10),
('garage.clock',               'garage',   'Pointer (prendre le service, pause, fin)',              1, 11),
('garage.move_others',         'garage',   'Déplacer la carte d''un autre',                         1, 12),
('garage.correct_shift',       'garage',   'Corriger un pointage',                                  1, 13),
('garage.edit_radio',          'garage',   'Modifier la fréquence radio',                           0, 14),
('garage.check_coverage',      'garage',   'Vérifier une couverture',                               0, 15),
('team.view',                  'team',     'Voir les fiches employés',                              1, 20),
('team.edit',                  'team',     'Modifier une fiche employé',                            1, 21),
('team.validate_signup',       'team',     'Valider ou refuser les inscriptions',                   0, 22),
('team.change_grade',          'team',     'Changer le grade',                                      1, 23),
('team.validate_slot_change',  'team',     'Valider un changement de créneau',                      1, 24),
('team.justify_absence',       'team',     'Poser une absence justifiée',                           1, 25),
('team.warn',                  'team',     'Poser un avertissement',                                1, 26),
('team.commend',               'team',     'Poser une félicitation',                                1, 27),
('team.declare_departure',     'team',     'Déclarer un départ',                                    1, 28),
('team.cancel_departure',      'team',     'Annuler un départ (réintégration)',                     1, 29),
('team.view_pay_history',      'team',     'Voir l''historique des primes',                         1, 30),
('team.import',                'team',     'Importer les employés (CSV Notion)',                    0, 31),
('hours.view',                 'hours',    'Voir le tableau des heures',                            1, 40),
('hours.correct',              'hours',    'Corriger depuis le tableau des heures',                 1, 41),
('compta.view',                'compta',   'Voir la compta',                                        0, 50),
('compta.edit',                'compta',   'Saisir CA, primes fixes et bonus',                      0, 51),
('compta.force_amount',        'compta',   'Forcer un montant de salaire',                          0, 52),
('compta.contracts_manage',    'compta',   'Créer et modifier les contrats',                        0, 53),
('compta.contracts_pay',       'compta',   'Cocher un contrat payé',                                0, 54),
('compta.expenses_manage',     'compta',   'Gérer les dépenses et les dons',                        0, 55),
('compta.expenses_pay',        'compta',   'Cocher une dépense payée',                              0, 56),
('compta.cut_week',            'compta',   'Couper la semaine (arrêt du pointage)',                 0, 57),
('compta.close_week',          'compta',   'Clôturer la semaine',                                   0, 58),
('compta.reopen_week',         'compta',   'Rouvrir une semaine',                                   0, 59),
('compta.brackets_manage',     'compta',   'Configurer les impôts et les paliers de plafond',       0, 60),
('compta.export_pdf',          'compta',   'Exporter une semaine en PDF',                           0, 61),
('settings.general',           'settings', 'Réglages généraux (pause, quota, départs, logos)',      0, 70),
('settings.grades',            'settings', 'Gérer les grades',                                      0, 71),
('settings.poles',             'settings', 'Gérer les pôles',                                       0, 72),
('settings.levels',            'settings', 'Gérer les niveaux de plafond',                          0, 73),
('settings.permissions',       'settings', 'Gérer les permissions',                                 0, 74),
('settings.slots',             'settings', 'Gérer les créneaux et quotas',                          0, 75),
('settings.zones',             'settings', 'Gérer les zones et stands',                             0, 76),
('settings.warning_types',     'settings', 'Gérer les types d''avertissement',                      0, 77),
('settings.fixed_expenses',    'settings', 'Gérer les dépenses fixes',                              0, 78),
('settings.external',          'settings', 'Attribuer les grades externes',                         0, 79),
('log.view',                   'log',      'Voir le journal d''activité',                           0, 90),
('log.undo',                   'log',      'Annuler depuis le journal',                             0, 91),
('trash.view',                 'log',      'Voir la corbeille',                                     0, 92),
('trash.restore',              'log',      'Restaurer depuis la corbeille',                         0, 93),
('testdata.manage',            'log',      'Charger / supprimer les données de test',               0, 94);

-- -----------------------------------------------------------------------------
-- Permissions par défaut des pôles
-- -----------------------------------------------------------------------------
-- Direction : gestion courante, sans réglages ni actions irréversibles.
INSERT INTO pole_default_permissions (pole_id, permission_key, scope) VALUES
(1, 'garage.view', 'all'), (1, 'garage.clock', 'self'), (1, 'garage.move_others', 'all'),
(1, 'garage.correct_shift', 'all'), (1, 'garage.edit_radio', 'all'), (1, 'garage.check_coverage', 'all'),
(1, 'team.view', 'all'), (1, 'team.edit', 'all'), (1, 'team.validate_signup', 'all'),
(1, 'team.change_grade', 'all'), (1, 'team.validate_slot_change', 'all'), (1, 'team.justify_absence', 'all'),
(1, 'team.warn', 'all'), (1, 'team.commend', 'all'), (1, 'team.declare_departure', 'all'),
(1, 'hours.view', 'all'), (1, 'hours.correct', 'all'),
(1, 'compta.view', 'all'), (1, 'compta.edit', 'all'), (1, 'compta.contracts_pay', 'all'),
(1, 'compta.expenses_pay', 'all'), (1, 'compta.cut_week', 'all'),
(1, 'log.view', 'all'), (1, 'trash.view', 'all');

-- Employés : leur pointage et leur propre fiche.
INSERT INTO pole_default_permissions (pole_id, permission_key, scope) VALUES
(2, 'garage.view', 'all'), (2, 'garage.clock', 'self'), (2, 'garage.check_coverage', 'all'),
(2, 'team.view', 'self'), (2, 'team.edit', 'self'), (2, 'hours.view', 'self');

-- -----------------------------------------------------------------------------
-- Permissions des grades
-- -----------------------------------------------------------------------------
-- Patron et Co-Patron : tout, sur tout.
INSERT INTO grade_permissions (grade_id, permission_key, scope)
SELECT g.id, p.permission_key, 'all'
FROM grades g CROSS JOIN permissions p
WHERE g.id IN (1, 2);

-- Autres grades internes : les valeurs par défaut de leur pôle.
INSERT INTO grade_permissions (grade_id, permission_key, scope)
SELECT g.id, d.permission_key, d.scope
FROM grades g
JOIN pole_default_permissions d ON d.pole_id = g.pole_id
WHERE g.id NOT IN (1, 2) AND g.is_external = 0;

-- Grades externes : voir le Garage seulement (à ajuster dans les Réglages).
INSERT INTO grade_permissions (grade_id, permission_key, scope) VALUES
(11, 'garage.view', 'all'), (11, 'garage.check_coverage', 'all'),
(12, 'garage.view', 'all');

-- -----------------------------------------------------------------------------
-- Créneaux (minutes depuis minuit)
-- -----------------------------------------------------------------------------
INSERT INTO slots (id, label, start_minute, end_minute, position, created_at) VALUES
(1, '00h – 06h', 0,    360,  1, NOW()),
(2, '06h – 12h', 360,  720,  2, NOW()),
(3, '12h – 16h', 720,  960,  3, NOW()),
(4, '16h – 20h', 960,  1200, 4, NOW()),
(5, '20h – 00h', 1200, 1440, 5, NOW());

-- -----------------------------------------------------------------------------
-- Zones et stands (photos à renseigner dans les Réglages : liens externes)
-- -----------------------------------------------------------------------------
INSERT INTO zones (id, name, zone_type, image_url, position, is_default, created_at) VALUES
(1, 'Atelier',          'workshop',     NULL, 1, 1, NOW()),
(2, 'Interventions',    'intervention', NULL, 2, 0, NOW()),
(3, 'Haut gradé',       'high_rank',    NULL, 3, 0, NOW()),
(4, 'Bahamas',          'stand',        NULL, 4, 0, NOW()),
(5, 'Mirror Park',      'stand',        NULL, 5, 0, NOW()),
(6, 'Place des Cubes',  'stand',        NULL, 6, 0, NOW());

-- -----------------------------------------------------------------------------
-- Types d'avertissement (sans malus au départ)
-- -----------------------------------------------------------------------------
INSERT INTO warning_types (name, malus_amount, position, created_at) VALUES
('Retard',       0, 1, NOW()),
('Comportement', 0, 2, NOW()),
('Absence',      0, 3, NOW());

-- Règles fiscales et paliers de plafond : volontairement vides. Un premier
-- jeu de règles (sans impôt) est créé à la première ouverture du site, puis
-- tout se configure sur la page Compta → Impôts.

-- -----------------------------------------------------------------------------
-- Compteurs d'identifiants : les lignes ci-dessus ont des id explicites,
-- PostgreSQL doit repartir après le plus grand.
-- -----------------------------------------------------------------------------
SELECT setval(pg_get_serial_sequence('poles', 'id'), (SELECT MAX(id) FROM poles));
SELECT setval(pg_get_serial_sequence('salary_levels', 'id'), (SELECT MAX(id) FROM salary_levels));
SELECT setval(pg_get_serial_sequence('grades', 'id'), (SELECT MAX(id) FROM grades));
SELECT setval(pg_get_serial_sequence('slots', 'id'), (SELECT MAX(id) FROM slots));
SELECT setval(pg_get_serial_sequence('zones', 'id'), (SELECT MAX(id) FROM zones));
