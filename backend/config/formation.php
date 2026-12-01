<?php

declare(strict_types=1);

/*
 * Libellés officiels de la formation (spec du profil académique, P4), jusqu'ici écrits dans chaque document. Ceux de
 * l'accréditation : le domaine et la mention restent vides tant que le chef de projet ne les a pas communiqués ; les
 * documents ne les impriment pas d'ici là.
 */
return [
    'domaine' => env('FORMATION_DOMAINE'),
    'mention' => env('FORMATION_MENTION'),
    'filiere' => 'Master en finances publiques',
    'diplome' => 'Master professionnel en finances publiques',
];
