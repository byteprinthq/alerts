<?php

return [
    'rights' => 'Ce que les personnes peuvent faire avec les alertes du serveur.',
    'right_view' => 'Voir les alertes, leurs destinations et l’historique. Sans ce droit, on ne reçoit pas d’alertes non plus.',
    'right_manage' => 'Créer, modifier et supprimer les alertes et destinations, envoyer des tests.',
    'kinds' => 'Où les alertes peuvent aller',
    'kinds_help' => 'Les destinations d’un type qui n’est plus autorisé ne reçoivent rien.',
    'kind_zrzur' => 'Zrzur',
    'kind_web' => 'Toute adresse https publique',
    'kind_mail' => 'E-mail à l’adresse du compte de la personne',
    'rules' => 'Alertes par serveur',
    'rules_help' => 'Les alertes existantes restent.',
    'places' => 'Destinations par serveur',
    'places_help' => 'Les destinations existantes restent.',
    'most' => 'Messages par heure vers une destination, au plus',
    'most_help' => 'Le surplus attend et est regroupé.',
    'days' => 'Conserver l’historique, en jours',
    'days_help' => 'Les entrées plus anciennes sont supprimées chaque nuit.',
    'all' => 'Messages de tout le panneau en une heure, au maximum',
    'all_help' => 'Les tests comptent aussi. Le reste attend.',
    'ports' => 'Autres ports que le 443',
    'ports_help' => 'Pour les adresses que les gens saisissent eux-mêmes. Chaque port ajouté leur permet de savoir si quelque chose y répond.',
];
