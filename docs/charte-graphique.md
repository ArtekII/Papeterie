# Charte graphique — Papeterie

![Logo Papeterie](../public/images/logo.svg)

Application de gestion de clients, de produits et de commandes. L’identité reprend
le carnet de papeterie, le bleu nuit et le jaune déjà présents dans la maquette.
Le logo vectoriel se trouve dans `public/images/logo.svg` ; il apparaît dans la
navigation, sur les écrans de connexion et dans l’onglet du navigateur.

| Usage | Couleur |
|---|---|
| Principale : texte, navigation, action principale | Bleu nuit `#14213d` |
| Accent : rubrique active et repères visuels | Jaune `#f5d547` |
| Fond de page / panneaux | `#dce2ee` / `#ffffff` |
| Texte secondaire | `#4f5c73` |
| Erreur / succès | `#b3261e` / `#1b6b43` |
| Focus clavier | Bleu `#2459a9` |

**Typographie et composants.** Police système sans dépendance externe, texte de
14 px, interligne de 1,5. Titres de 26 et 18 px. Cartes arrondies de 8 px.
Trois niveaux de boutons : principal, secondaire et danger. Champs et boutons
principaux d’au moins 44 px de haut ; tableaux dans une zone de défilement local
sur téléphone. Les formulaires, tableaux et messages partagent les mêmes styles.

**Ton.** Français direct, phrases courtes, action et solution explicites :
« Client enregistré. », « Vérifiez votre adresse e-mail. », « Réinitialiser les
filtres ». Une erreur est toujours expliquée en texte, près du champ concerné.
La couleur seule ne porte jamais le sens d’un message.

**Contraste mesuré.** Outil local : `node --test tests/JavaScript/contrast.test.cjs`.
Calcul sRGB de luminance relative, vérification à 4,5:1 pour les textes actifs.
Onze combinaisons passent : minimum **5,19:1** (texte secondaire sur fond de page),
texte principal sur blanc **15,97:1**, bleu sur jaune **11,02:1**, erreur sur
blanc **6,54:1**. Les valeurs proviennent des variables CSS réelles.

**Téléphone.** Navigation en haut sous 600 px, blocs empilés, titres et actions
revenant à la ligne. Contrôle Chrome sur 320, 375, 768 et 1280 px : aucun
débordement horizontal de la page ; les tableaux conservent leur propre défilement.

Référence : `Maquette.pdf`. Styles : `public/css/app.css` et `orders.css`.
