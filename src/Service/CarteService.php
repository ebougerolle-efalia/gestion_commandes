<?php

namespace App\Service;

use App\Entity\Carte;
use App\Entity\Categorie;
use App\Entity\Produit;
use Doctrine\ORM\EntityManagerInterface;

class CarteService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** Duplique une carte avec ses catégories et produits (sans les commandes) */
    public function dupliquer(Carte $source, string $nouveauNom): Carte
    {
        $nouvelle = new Carte();
        $nouvelle->setNom($nouveauNom);
        $this->em->persist($nouvelle);
        $this->em->flush(); // Pour obtenir l'id

        $mappingCategories = [];

        // Copier les catégories
        foreach ($source->getCategories() as $catSource) {
            $cat = new Categorie();
            $cat->setNom($catSource->getNom());
            $cat->setOrdre($catSource->getOrdre());
            $cat->setCarte($nouvelle);
            $this->em->persist($cat);
            $this->em->flush();
            $mappingCategories[$catSource->getId()] = $cat;
        }

        // Copier les produits
        $suffix = '_c' . $nouvelle->getId();
        foreach ($source->getProduits() as $prodSource) {
            $prod = new Produit();
            $prod->setCode($prodSource->getCode() . $suffix);
            $prod->setNom($prodSource->getNom());
            $prod->setPrix($prodSource->getPrix());
            $prod->setUnite($prodSource->getUnite());
            $prod->setAPeser($prodSource->isAPeser());
            $prod->setCommandeAuPoids($prodSource->isCommandeAuPoids());
            $prod->setActif($prodSource->isActif());
            $prod->setCarte($nouvelle);

            if ($prodSource->getCategorie() && isset($mappingCategories[$prodSource->getCategorie()->getId()])) {
                $prod->setCategorie($mappingCategories[$prodSource->getCategorie()->getId()]);
            }

            $this->em->persist($prod);
        }

        $this->em->flush();

        return $nouvelle;
    }

    /**
     * Crée une nouvelle carte (catégories + produits) depuis un fichier JSON :
     * {"nom": "...", "categories": [{"nom": "...", "produits": [{"nom": "...", "prix": 9.9, "unite": "pers."}]}]}
     * N'affecte aucune autre carte ni aucune commande.
     */
    public function importer(array $data, ?string $nomForce = null): Carte
    {
        $nom = trim((string) ($nomForce ?: ($data['nom'] ?? '')));
        if ($nom === '') {
            throw new \InvalidArgumentException('Nom de carte manquant (champ "nom" du fichier ou saisi).');
        }
        if ($this->em->getRepository(Carte::class)->findOneBy(['nom' => $nom])) {
            throw new \InvalidArgumentException(sprintf('Une carte "%s" existe déjà.', $nom));
        }
        if (empty($data['categories']) || !is_array($data['categories'])) {
            throw new \InvalidArgumentException('Aucune catégorie dans le fichier.');
        }

        // Valider tout le fichier avant d'écrire quoi que ce soit
        foreach ($data['categories'] as $i => $c) {
            if (trim((string) ($c['nom'] ?? '')) === '') {
                throw new \InvalidArgumentException(sprintf('Catégorie n°%d sans nom.', $i + 1));
            }
            foreach ($c['produits'] ?? [] as $p) {
                if (trim((string) ($p['nom'] ?? '')) === '' || !is_numeric($p['prix'] ?? null)) {
                    throw new \InvalidArgumentException(sprintf('Produit invalide dans "%s" : nom et prix requis.', $c['nom']));
                }
                $unite = $p['unite'] ?? Produit::UNITE_PIECE;
                if (!in_array($unite, Produit::UNITES, true)) {
                    throw new \InvalidArgumentException(sprintf('Unité "%s" inconnue pour "%s" (attendu : %s).', $unite, $p['nom'], implode(', ', Produit::UNITES)));
                }
            }
        }

        return $this->em->wrapInTransaction(function () use ($data, $nom): Carte {
            $carte = new Carte();
            $carte->setNom($nom);
            $this->em->persist($carte);
            $this->em->flush(); // Pour obtenir l'id (suffixe des codes)

            $codes = [];
            foreach (array_values($data['categories']) as $ordre => $c) {
                $cat = new Categorie();
                $cat->setNom(trim($c['nom']));
                $cat->setOrdre($ordre);
                $cat->setCarte($carte);
                $this->em->persist($cat);

                foreach ($c['produits'] ?? [] as $p) {
                    $prod = new Produit();
                    $prod->setNom(trim($p['nom']));
                    $prod->setPrix((float) $p['prix']);
                    $prod->setUnite($p['unite'] ?? Produit::UNITE_PIECE);
                    $prod->setAPeser((bool) ($p['a_peser'] ?? false));
                    $prod->setCommandeAuPoids($prod->isAPeser() && (bool) ($p['commande_au_poids'] ?? false));
                    $prod->setActif((bool) ($p['actif'] ?? true));
                    $prod->setCategorie($cat);
                    $prod->setCarte($carte);

                    $base = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $prod->getNom());
                    $base = trim(substr(preg_replace('/[^a-z0-9]+/', '_', $base), 0, 60), '_') . '_c' . $carte->getId();
                    $code = $base;
                    for ($n = 2; isset($codes[$code]); $n++) {
                        $code = $base . '_' . $n;
                    }
                    $codes[$code] = true;
                    $prod->setCode($code);

                    $this->em->persist($prod);
                }
            }
            $this->em->flush();
            $this->em->refresh($carte); // Recharge les collections (compteurs)

            return $carte;
        });
    }
}
