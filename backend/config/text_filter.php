<?php

/*
 * Filtre de texte fr / en (FR-I-10) : messages, biographie, nom d'affichage. Liste de DÉPART, écrite sans relecture de
 * modérateur : elle ne couvre ni l'argot local, ni les langues africaines, ni tous les contournements. À compléter avec les
 * signalements réels et à faire relire avant l'ouverture au public. Voir docs/runbooks/filtre-texte.md.
 *
 * Écriture des termes : minuscules, sans accent, sans ponctuation sauf l'apostrophe ; un espace vaut « un ou plusieurs
 * espaces ». Chaque lettre peut être répétée (« connaaard »), le pluriel est accepté, les mots ne sont reconnus que
 * entiers (« computer » ne contient pas « pute »). Évitez les mots courants dans une autre langue (« retard » en
 * français) : un refus à tort bloque un membre.
 */
return [

    // Refusés (422 content_not_allowed) : le texte n'est pas enregistré, le membre le reformule.
    'blocked' => [
        'insultes_fr' => [
            'connard', 'connasse', 'salope', 'salopard', 'pute', 'enculer', 'encule', 'enculee', 'fdp', 'ntm',
            'nique ta mere', 'nique ta race', 'fils de pute', 'fille de pute', 'ta gueule', 'va te faire foutre', 'va te faire enculer',
        ],
        'haine_fr' => [
            'bougnoule', 'bicot', 'negre', 'negresse', 'youpin', 'gouine', 'tarlouze', 'tapette', 'pede',
            'sale noir', 'sale noire', 'sale arabe', 'sale juif', 'sale juive', 'sale blanc', 'sale blanche', 'sale negre', 'sale pede',
            'sale gouine', 'sale race', 'sale singe', 'retourne dans ton pays', 'rentre dans ton pays',
        ],
        'menaces_fr' => [
            'je vais te tuer', 'je te tue', 'je vais te buter', 'je vais te crever', 'je vais te violer', 'je te viole',
            'je vais te defoncer', 'je vais te massacrer', 'je vais t\'egorger', 'tu vas mourir', 'va crever', 'suicide toi',
            'va te suicider', 'j\'espere que tu meurs', 'j\'espere que tu creves',
        ],
        'insultes_en' => [
            'fuck you', 'fuck off', 'motherfucker', 'mother fucker', 'bitch', 'cunt', 'whore', 'slut', 'asshole', 'son of a bitch',
            'piece of shit', 'shut the fuck up', 'stfu', 'kys', 'retarded',
        ],
        'haine_en' => [
            'nigger', 'faggot', 'dyke', 'tranny', 'chink', 'spic', 'kike', 'wetback', 'dirty arab', 'dirty jew',
            'go back to your country',
        ],
        'menaces_en' => [
            'i will kill you', 'i\'ll kill you', 'i am going to kill you', 'i will rape you', 'i\'ll rape you', 'i will beat you up',
            'i\'ll beat you up', 'kill yourself', 'go die', 'you should die', 'i hope you die',
        ],
    ],

    // Notés dans la fiche du membre (risk_events), sans bloquer. Au plus une note par signal, par membre et par jour.
    // Les motifs s'appliquent au texte en minuscules sans accent (« J’ai » devient « j'ai »).
    'signals' => [
        // Politique de tolérance zéro pour les mineurs (FR-I-7) : note forte.
        'minor_age' => [
            'weight' => 20,
            'patterns' => [
                '/\bj\'?ai\s+(?:[0-9]|1[0-7])\s*ans?\b/',
                '/\bje\s+suis\s+mineure?\b/',
                '/\bi\s*(?:\'?m|am)\s+(?:[0-9]|1[0-7])\s*(?:years?|yrs?|yr|yo|y\/o)\b/',
                '/\bi\s*(?:\'?m|am)\s+(?:a\s+)?(?:minor|underage)\b/',
            ],
        ],
        'paid_sexual' => [
            'weight' => 10,
            'patterns' => [
                '/\b(?:escorts?|call\s*girls?)\b/',
                '/\bmassages?\s+(?:sensuels?|erotiques?|tantriques?|naturistes?|sexuels?|sensual|erotic)\b/',
                '/\b(?:sexe|sex|sexuel(?:le)?s?|sexual)\b.{0,30}\b(?:contre|pour|against|for)\b.{0,15}\b(?:argent|money|euros?|cash|dollars?|fcfa)\b/',
                '/\b\d{2,4}\s*(?:eur|euros?|\$|usd|fcfa)\s*(?:l\'?heure|\/\s*h|par\s+heure|an\s+hour|per\s+hour|the\s+hour)\b/',
            ],
        ],
        // Échange de coordonnées : schéma courant des arnaques sentimentales, mais aussi usage normal entre deux membres.
        'offplatform_contact' => [
            'weight' => 3,
            'patterns' => [
                '/(?<![\d.])(?:\+|00)?(?:\d[\s.\-]?){9,14}\d(?!\d)/',
                '/\b(?:whats\s*app|telegram|snapchat|snap|instagram|insta|viber|wechat|tiktok)\b/',
                '/[a-z0-9._%+\-]+@[a-z0-9\-]+(?:\.[a-z0-9\-]+)+/',
            ],
        ],
        'external_link' => [
            'weight' => 2,
            'patterns' => [
                '/\bhttps?:\/\/\S+/',
                '/\bwww\.\S+/',
                '/(?<![@\w.\-])[a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.(?:com|net|org|fr|io|me|co|app|ly|info|xyz|ru|cn|biz|link|site|online|shop|store|club|cc|tv|ws)\b(?:\/\S*)?/',
            ],
        ],
    ],

];
