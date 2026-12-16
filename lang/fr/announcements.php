<?php

// Paramètres › Annonces et le bandeau en haut de chaque page.
return [
    'heading' => 'Annonces',
    'description' => 'Messages affichés en haut de chaque page entre une heure de début et une heure de fin. Un utilisateur peut en fermer une ; elle réapparaît à sa prochaine connexion.',
    'add' => 'Ajouter une annonce',
    'new_heading' => 'Nouvelle annonce',
    'edit_heading' => 'Modifier « :name »',
    'search' => 'Rechercher par titre ou message…',
    'empty_title' => 'Aucune annonce pour l’instant',
    'empty' => 'Utilisez « Ajouter une annonce » pour informer les utilisateurs d’une fermeture, d’un changement ou d’une bonne nouvelle.',
    'empty_read_only' => 'Les annonces ajoutées par un administrateur apparaissent ici.',
    'delete' => 'Supprimer l’annonce',
    'added' => 'L’annonce « :name » a été ajoutée.',
    'updated' => 'L’annonce « :name » a été enregistrée.',
    'deleted' => 'L’annonce « :name » a été supprimée.',

    'languages' => 'Langues',
    'language' => [
        'en' => 'English',
        'ar' => 'العربية',
        'fr' => 'Français',
    ],
    'language_has_errors' => 'Cette langue a des champs à corriger.',
    'optional_language' => 'Facultatif. S’il est vide, les utilisateurs de cette langue voient le texte anglais.',
    'title' => 'Titre',
    'body' => 'Message',
    'style' => 'Style',
    'styles' => [
        'info' => 'Information',
        'important' => 'Important',
        'success' => 'Bonne nouvelle',
    ],
    'audience' => 'Afficher à',
    'audiences' => [
        'all' => 'Tout le monde',
        'staff' => 'Personnel uniquement',
        'customers' => 'Utilisateurs clients',
    ],
    'customer' => 'Quel client',
    'all_customers' => 'Tous les clients',
    'starts_at' => 'Début',
    'ends_at' => 'Fin',
    'time_zone_hint' => 'Heure de l’entreprise (:zone).',
    'preview' => 'Aperçu',
    'preview_title' => 'Votre titre',
    'preview_body' => 'Votre message apparaît ici.',
    'states' => [
        'scheduled' => 'Programmée',
        'active' => 'Affichée',
        'ended' => 'Terminée',
    ],

    'errors' => [
        'title_required' => 'Saisissez un titre en anglais.',
        'body_required' => 'Saisissez un message en anglais.',
        'starts_required' => 'Choisissez le début.',
        'ends_required' => 'Choisissez la fin.',
        'date_format' => 'Choisissez une date et une heure.',
        'ends_after_starts' => 'La fin doit être après le début.',
    ],

    'banner' => [
        'label' => 'Annonce',
        'close' => 'Fermer l’annonce : :title',
        'close_short' => 'Fermer',
        'more' => '{1} Afficher 1 autre annonce|[2,*] Afficher :count autres annonces',
        'less' => 'Afficher moins',
    ],
];
