# Suivi d'avancement du binôme : niveau 3, partie 2 (confort et robustesse)

> Fichier à remplir au fil du projet et à rendre au format Markdown.
> Garder la structure telle quelle : remplacer uniquement les champs `…` et cocher les cases `[x]`.
> L'usage de l'IA est autorisé. Chaque usage se déclare dans la section « Usage de l'IA » et chaque code généré doit être compris, testé et expliqué par les deux membres.

## Identité du binôme

| Champ | Valeur |
|---|---|
| Membre 1 (nom, prénom) | ArtekII |
| ETU 1 (numéro étudiant du membre 1) | 4248 |
| Membre 2 (nom, prénom) | nyaina30 |
| ETU 2 (numéro étudiant du membre 2) | 4026 |
| Contexte choisi (gargote, papeterie, autre) | papeterie |
| Nom du projet | Papeterie |
| Adresse du dépôt Git | https://github.com/ArtekII/Papeterie.git |

**Légende des statuts :** `À faire` · `En cours` · `Terminé` · `Bloqué`

---

## Prérequis : niveau 3, partie 1 validée

- [x] Mot de passe oublié fonctionnel (jeton expirant et à usage unique)
- [x] Vérification de l'adresse e-mail fonctionnelle
- [x] Journal des actions sensibles consultable par l'administrateur
- [x] Historique des changements de statut visible dans le détail d'une commande
- [x] Les tests de sécurité de la partie 1 sont réussis

**Points de la partie 1 encore fragiles à corriger avant de continuer :** l’adaptation des anciens tests, l’envoi reel des emails et le renforcement des contraintes SQLite

---

## Vue d'ensemble

| # | Étape | Statut | Date de fin |
|---|---|---|---|
| 1 | Corbeille et restauration | À faire | … |
| 2 | Alertes du tableau de bord | Terminé | 2026-12-14 |
| 3 | Préférences de l'utilisateur | À faire | … |
| 4 | Gestion de la perte de connexion | À faire | … |
| 5 | Contrôle qualité final | À faire | … |
| 6 | Jalon final du niveau 3 et démonstration | À faire | … |

---

## Étape 1 : Corbeille et restauration

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Écran de la corbeille (éléments dont `deleted_at` est rempli) | [ ] | … | … |
| Restauration d'un élément | [ ] | … | … |
| Suppression définitive depuis la corbeille, réservée à l'administrateur | [ ] | … | … |
| Restauration et suppression définitive écrites dans le journal | [ ] | … | … |
| Règle appliquée aux données liées lors d'une restauration | [ ] | … | … |

**Règle retenue pour les données liées (exemple : restaurer un client restaure-t-il ses commandes ?) et justification :**

…

**Question à trancher et réponse du binôme : faut-il vider la corbeille automatiquement après un certain délai ? Pourquoi ?**

…

---

## Étape 2 : Alertes du tableau de bord

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Alerte de stock bas, avec un seuil défini | [x] | 2026-12-14 | … |
| Alerte de commandes en retard | [x] | 2026-12-14 | … |
| Alertes affichées avec un texte et une icône, pas la couleur seule | [x] | 2026-12-14 | … |
| Lien de chaque alerte vers la liste filtrée correspondante | [x] | 2026-12-14 | … |
| Calcul des alertes réalisé côté base de données | [x] | 2026-12-14 | … |

**Définitions retenues :**

- Seuil de stock bas (valeur fixe ou propre à chaque produit) : valeur globale de **10** par défaut, configurable via `dashboard.low_stock_threshold` (`DASHBOARD_LOW_STOCK_THRESHOLD` dans l’environnement). Seuls les produits actifs (non archivés) sont comptés.
- Critère d'une commande en retard : commande **validée**, non archivée, dont `ordered_at` est antérieur ou égal à la date du jour moins **7 jours** (borne incluse). Le délai est configurable via `dashboard.late_order_days` (`DASHBOARD_LATE_ORDER_DAYS`). Les brouillons, commandes livrées, annulées et archivées sont exclus.

**Requête SQL de l'alerte de stock bas (à coller) :**

```sql
SELECT COUNT(*) FROM products WHERE deleted_at IS NULL AND stock <= :threshold;
```

**Requête SQL de l'alerte de commandes en retard (à coller) :**

```sql
SELECT COUNT(*) FROM orders WHERE deleted_at IS NULL AND status = 'validated' AND ordered_at <= :cutoff;
```

---

## Étape 3 : Préférences de l'utilisateur

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Table des préférences (par exemple `UserPreference`) ajoutée au schéma | [x] | 2026-12-14 | … |
| Choix de la langue (au moins deux langues pour les libellés principaux) | [x] | … | … |
| Activation et désactivation des notifications | [x] | … | … |
| Préférences enregistrées côté serveur | [x] | … | … |
| Préférences retrouvées après déconnexion puis connexion depuis un autre navigateur | [x] | … | … |

---

**Organisation retenue pour les textes traduits (fichiers de langue, tableau, autre) et justification :**

**Portée de la traduction :** Le choix "coquille + titres/boutons principaux" a été retenu. Cela signifie que seuls les principaux repères linguistiques ont été traduits, sans couvrir l'intégralité du contenu de l'application.

**Ce qui est traduit :**
- **Coquille (layout/nav) :** libellés de navigation, rôles, déconnexion, statut de chargement, fil d'Ariane, titre `<html lang>`, icônes d'alerte.
- **Titres et en-têtes de page (`block title` / `block heading`) :** accueil, clients, produits, commandes, archives, comptes, préférences, erreurs 404/500, pages d'authentification (connexion, mot de passe oublié, etc.).
- **Boutons principaux :** "Enregistrer", "Créer", "Nouvelle commande", "Voir les...", "Se connecter", "Se déconnecter", "Appliquer", "Filtrer", "Afficher", "Réinitialiser", "Archiver", "Supprimer", "Valider", "Marquer comme livrée", "Annuler".
- **Alertes du tableau de bord :** "Stock bas", "Commandes en retard" (avec pluriel dynamique).

**Ce qui reste en français (documenté comme limite) :**
- Libelles de champs de formulaire, aides contextuelles, messages de validation.
- Statuts metier (status de commande, rôle utilisateur dans les tableaux).
- En tetes de tableaux et légendes.
- Pages d'authentification pour les invités (aucune préférence utilisateur chargée, donc toujours en français).
- Tableaux de bord métriques et indicateurs chiffrés.

**Justification de ce choix :** Cette portée limitée a ete retenue pour minimiser l'impact sur les templates et les tests existants, tout offrant une visibilité claire de l'interface lorsque la langue change. La totalité des textes pourrait être traduite dans un futur lot, mais cela aurait requis la mise a jour de nombreux fichiers de template et aurait probablement réintroduit les difficultes de test rencontrées précédemment (38 erreurs PHPUnit liées à la fonction `t()` dans les environnements de test Twig).

**Fichiers de langue :** `app/lang/fr.php` et `app/lang/en.php` contenant les mêmes clés hiérarchiques (nav, role, common, page, preferences, alerts). La fallback est assurée : clé inconnue → repli français → clé brute.

---

## Étape 4 : Gestion de la perte de connexion

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Message clair lorsqu'une requête échoue faute de réseau | [ ] | … | … |
| Saisie du formulaire conservée après l'échec | [ ] | … | … |
| Bouton pour réessayer | [ ] | … | … |
| Détection de l'état en ligne ou hors ligne | [ ] | … | … |
| Aucun doublon créé lorsque l'utilisateur réessaie | [ ] | … | … |

**Méthode du test (par exemple coupure du réseau dans les outils du navigateur) et résultat :**

…

**Explication en 3 lignes : pourquoi un nouvel essai peut créer un doublon et comment l'éviter :**

…

---

## Étape 5 : Contrôle qualité final

- [ ] Aucun secret (mot de passe, clé, identifiant de messagerie) dans le dépôt Git
- [ ] Droits vérifiés sur chaque route, y compris les nouvelles (corbeille, journal, préférences)
- [ ] Base SQLite recréée de zéro à partir des scripts, sans erreur
- [ ] Parcours principaux relus par le binôme sur téléphone et sur ordinateur
- [ ] Liste des fonctions non terminées, avec leur état, rédigée dans le `README`
- [ ] (Optionnel) Tests automatisés sur les parcours critiques

**Faiblesses connues du projet, expliquées honnêtement :** …

---

## Étape 6 : Jalon final du niveau 3 et démonstration

- [ ] Dépôt Git propre, avec un historique de commits lisible
- [ ] `README` à jour (installation, lancement, comptes de démonstration)
- [ ] `schema.sql` et `seed.sql` à jour
- [ ] Note de recherche complète, sources incluses

**Scénario de démonstration du niveau 3 réalisé sans erreur :**

- [ ] Demander la réinitialisation d'un mot de passe et suivre le lien reçu
- [ ] Vérifier une adresse e-mail à l'inscription
- [ ] Changer le statut d'une commande et consulter son historique
- [ ] Supprimer un élément, le retrouver dans la corbeille, puis le restaurer
- [ ] Montrer une alerte de stock bas et suivre son lien vers la liste filtrée
- [ ] Changer la langue et vérifier qu'elle est conservée après reconnexion
- [ ] Consulter le journal en tant qu'administrateur et y retrouver les actions précédentes
- [ ] Simuler une perte de connexion pendant un envoi de formulaire

**Adresse du dernier commit : …**

---

## Usage de l'IA

Une ligne par usage significatif (génération de code, correction d'erreur, explication, idée de conception).

| Étape | Outil utilisé | Demande faite (résumée) | Vérification effectuée | Modifications apportées au résultat |
|---|---|---|---|---|
| … | … | … | … | … |

**Un exemple où la réponse de l'IA était fausse ou inadaptée, et la façon de le repérer :**

…

**Une notion comprise grâce à l'IA et expliquée ici avec les mots du binôme :**

…

---

## Journal de séance

Une ligne par séance de travail.

| Date | Durée | Réalisé | Reste à faire | Blocages |
|---|---|---|---|---|
| … | … | … | … | … |

---

## Répartition du travail pour la partie 2

| Membre | Principales contributions |
|---|---|
| Membre 1 (ETU 1) | … |
| Membre 2 (ETU 2) | … |

---

## Bilan final du projet

**Points réussis :** …

**Difficultés principales du projet :** …

**Notions apprises sur les fondamentaux du web (routes, données envoyées, accès à la base) :** …

**Évolution de la façon de travailler avec l'IA entre le niveau 1 et le niveau 3 :** …

**Points à reprendre avec l'enseignant :** …
