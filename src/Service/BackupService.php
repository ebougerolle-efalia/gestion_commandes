<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

class BackupService
{
    public function __construct(private Connection $conn)
    {
    }

    /** Export complet en tableau associatif */
    public function export(): array
    {
        return [
            'version' => '2.0',
            'date' => (new \DateTime())->format('c'),
            'data' => [
                'parametres' => $this->conn->executeQuery('SELECT * FROM parametres')->fetchAllAssociative(),
                'boutiques' => $this->conn->executeQuery('SELECT * FROM boutiques ORDER BY ordre, id')->fetchAllAssociative(),
                'cartes_boutiques' => $this->conn->executeQuery('SELECT * FROM cartes_boutiques')->fetchAllAssociative(),
                'cartes' => $this->conn->executeQuery('SELECT * FROM cartes ORDER BY id')->fetchAllAssociative(),
                'lieux_retrait' => $this->conn->executeQuery('SELECT * FROM lieux_retrait ORDER BY ordre, id')->fetchAllAssociative(),
                'clients' => $this->conn->executeQuery('SELECT * FROM clients ORDER BY id')->fetchAllAssociative(),
                'categories' => $this->conn->executeQuery('SELECT * FROM categories ORDER BY carte_id, ordre')->fetchAllAssociative(),
                'produits' => $this->conn->executeQuery('SELECT * FROM produits ORDER BY carte_id, nom')->fetchAllAssociative(),
                'composants' => $this->conn->executeQuery('SELECT * FROM composants ORDER BY menu_id, ordre')->fetchAllAssociative(),
                'commandes' => $this->exportCommandes(),
            ],
        ];
    }

    private function exportCommandes(): array
    {
        $commandes = $this->conn->executeQuery('SELECT * FROM commandes ORDER BY carte_id, created_at DESC')->fetchAllAssociative();

        foreach ($commandes as &$cmd) {
            $cmd['lignes'] = $this->conn->executeQuery(
                'SELECT * FROM lignes_commande WHERE commande_id = ?',
                [$cmd['id']]
            )->fetchAllAssociative();
        }

        return $commandes;
    }

    /**
     * Import depuis un tableau (structure version 2.0).
     * Les sauvegardes d'avant la gestion des clients n'ont pas de « clients » : les fiches sont alors
     * recréées à partir des commandes (voir ClientService::rattacherCommandesOrphelines, appelé après l'import).
     */
    public function import(array $data): array
    {
        if (!isset($data['categories'], $data['produits'], $data['commandes'])) {
            throw new \InvalidArgumentException('Format de sauvegarde invalide');
        }

        $this->conn->beginTransaction();

        try {
            // Boutiques et paramètres : mis à jour sans être vidés, pour garder les boutiques
            // attribuées aux utilisateurs (absents des anciennes sauvegardes : on garde l'existant)
            foreach ($data['boutiques'] ?? [] as $b) {
                $this->conn->executeStatement(
                    'INSERT INTO boutiques (id, nom, adresse, code_postal, ville, telephone, email, ordre, actif) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON CONFLICT(id) DO UPDATE SET nom = excluded.nom, adresse = excluded.adresse, code_postal = excluded.code_postal,
                        ville = excluded.ville, telephone = excluded.telephone, email = excluded.email, ordre = excluded.ordre, actif = excluded.actif',
                    [$b['id'], $b['nom'], $b['adresse'] ?? null, $b['code_postal'] ?? null, $b['ville'] ?? null,
                     $b['telephone'] ?? null, $b['email'] ?? null, $b['ordre'] ?? 0, $b['actif'] ?? 1]
                );
            }
            $colonnesParametres = array_column($this->conn->executeQuery('PRAGMA table_info(parametres)')->fetchAllAssociative(), 'name');
            foreach ($data['parametres'] ?? [] as $p) {
                // Colonnes connues seulement (les noms viennent du fichier importé)
                $p = array_intersect_key($p, array_flip($colonnesParametres));
                $colonnes = array_keys($p);
                $this->conn->executeStatement(
                    sprintf('INSERT OR REPLACE INTO parametres (%s) VALUES (%s)', implode(', ', $colonnes), implode(', ', array_fill(0, count($colonnes), '?'))),
                    array_values($p)
                );
            }

            // Vider les tables
            $this->conn->executeStatement('DELETE FROM cartes_boutiques');
            $this->conn->executeStatement('DELETE FROM lignes_commande');
            $this->conn->executeStatement('DELETE FROM commandes');
            $this->conn->executeStatement('DELETE FROM clients');
            $this->conn->executeStatement('DELETE FROM composants');
            $this->conn->executeStatement('DELETE FROM produits');
            $this->conn->executeStatement('DELETE FROM categories');
            $this->conn->executeStatement('DELETE FROM cartes');
            $this->conn->executeStatement('DELETE FROM lieux_retrait');

            // Restaurer les lieux de retrait (absents des anciennes sauvegardes)
            foreach ($data['lieux_retrait'] ?? [] as $lr) {
                $this->conn->executeStatement(
                    'INSERT INTO lieux_retrait (id, nom, ordre, actif, par_defaut, boutique_id) VALUES (?, ?, ?, ?, ?, ?)',
                    [$lr['id'], $lr['nom'], $lr['ordre'] ?? 0, $lr['actif'] ?? 1, $lr['par_defaut'] ?? 0, $lr['boutique_id'] ?? null]
                );
            }

            // Restaurer les clients (absents des anciennes sauvegardes)
            foreach ($data['clients'] ?? [] as $cl) {
                $this->conn->executeStatement(
                    'INSERT INTO clients (id, nom, telephone, email, commentaire, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                    [$cl['id'], $cl['nom'], $cl['telephone'] ?? null, $cl['email'] ?? null, $cl['commentaire'] ?? null, $cl['created_at'] ?? date('Y-m-d H:i:s')]
                );
            }

            // Restaurer les cartes
            if (!empty($data['cartes'])) {
                foreach ($data['cartes'] as $c) {
                    $this->conn->executeStatement(
                        'INSERT INTO cartes (id, nom, created_at) VALUES (?, ?, ?)',
                        [$c['id'], $c['nom'], $c['created_at'] ?? date('Y-m-d H:i:s')]
                    );
                }
            } else {
                $this->conn->executeStatement("INSERT INTO cartes (id, nom) VALUES (1, 'Import')");
            }

            foreach ($data['cartes_boutiques'] ?? [] as $cb) {
                $this->conn->executeStatement('INSERT INTO cartes_boutiques (carte_id, boutique_id) VALUES (?, ?)', [$cb['carte_id'], $cb['boutique_id']]);
            }

            // Restaurer les catégories
            foreach ($data['categories'] as $c) {
                $this->conn->executeStatement(
                    'INSERT INTO categories (id, nom, ordre, carte_id) VALUES (?, ?, ?, ?)',
                    [$c['id'], $c['nom'], $c['ordre'] ?? 0, $c['carte_id'] ?? 1]
                );
            }

            // Restaurer les produits
            foreach ($data['produits'] as $p) {
                $this->conn->executeStatement(
                    'INSERT INTO produits (id, code, nom, prix, unite, categorie_id, actif, a_peser, commande_au_poids, carte_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $p['id'], $p['code'], $p['nom'], $p['prix'],
                        $p['unite'] ?? 'pièce', $p['categorie_id'] ?? null,
                        $p['actif'] ?? 1, $p['a_peser'] ?? 0, $p['commande_au_poids'] ?? 0, $p['carte_id'] ?? 1,
                    ]
                );
            }

            // Restaurer la composition des menus (absente des anciennes sauvegardes)
            foreach ($data['composants'] ?? [] as $co) {
                $this->conn->executeStatement(
                    'INSERT INTO composants (id, menu_id, produit_id, quantite, ordre, choix) VALUES (?, ?, ?, ?, ?, ?)',
                    [$co['id'], $co['menu_id'], $co['produit_id'], $co['quantite'] ?? 1, $co['ordre'] ?? 0, $co['choix'] ?? null]
                );
            }

            // Restaurer les commandes
            foreach ($data['commandes'] as $cmd) {
                $this->conn->executeStatement(
                    'INSERT INTO commandes (id, numero, numero_devis, nom_client, telephone, total, acompte, date_retrait, creneau_retrait, lieu_retrait_id, retiree_le, commentaire, date_creation, created_at, carte_id, client_id, boutique_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $cmd['id'], $cmd['numero'], $cmd['numero_facture'] ?? $cmd['numero_devis'] ?? null,
                        $cmd['nom_client'], $cmd['telephone'], $cmd['total'], $cmd['acompte'],
                        $cmd['date_retrait'] ?? null, $cmd['creneau_retrait'] ?? null, $cmd['lieu_retrait_id'] ?? null,
                        $cmd['retiree_le'] ?? null,
                        $cmd['commentaire'] ?? null, $cmd['date_creation'],
                        $cmd['created_at'] ?? date('Y-m-d H:i:s'), $cmd['carte_id'] ?? 1,
                        isset($data['clients']) ? ($cmd['client_id'] ?? null) : null,
                        $cmd['boutique_id'] ?? null,
                    ]
                );

                foreach ($cmd['lignes'] ?? [] as $l) {
                    $this->conn->executeStatement(
                        'INSERT INTO lignes_commande (id, commande_id, produit_code, produit_nom, quantite, prix_unitaire, unite, a_peser, montant_pese, nombre_parts, commande_au_poids, poids_commande, commentaire, produit_fait, plats_faits, choix_plats) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $l['id'], $l['commande_id'], $l['produit_code'], $l['produit_nom'],
                            $l['quantite'], $l['prix_unitaire'], $l['unite'] ?? 'pièce',
                            $l['a_peser'] ?? 0, $l['montant_pese'] ?? 0, $l['nombre_parts'] ?? 0,
                            $l['commande_au_poids'] ?? 0, $l['poids_commande'] ?? 0,
                            $l['commentaire'] ?? null, $l['produit_fait'] ?? 0,
                            $l['plats_faits'] ?? null, $l['choix_plats'] ?? null,
                        ]
                    );
                }
            }

            // Commandes sans boutique (anciennes sauvegardes) : première boutique
            $this->conn->executeStatement(
                'UPDATE commandes SET boutique_id = (SELECT id FROM boutiques ORDER BY ordre, id LIMIT 1) WHERE boutique_id IS NULL'
            );

            $this->conn->commit();

            return [
                'categories' => count($data['categories']),
                'produits' => count($data['produits']),
                'commandes' => count($data['commandes']),
                'clients' => count($data['clients'] ?? []),
            ];
        } catch (\Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }
    }
}
