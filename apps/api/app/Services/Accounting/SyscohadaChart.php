<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;

/**
 * The SYSCOHADA révisé (OHADA 2017) chart: the class headings and the accounts
 * a cooperative, a microfinance institution or a school commonly needs. It is
 * a starting point: an administrator adds, renames and deactivates accounts.
 *
 * Mobile money treasury: the revised plan has the sub-account 55 "Instruments
 * de monnaie électronique" (551 "Monnaie électronique") in class 5, so the
 * wallets are 5511 Wave, 5512 Orange Money, 5513 MTN MoMo rather than 52x,
 * which stays the banks' (521). The mapping provider => account is a setting
 * (Règles), so an accountant who prefers 5211… changes it without code.
 */
final class SyscohadaChart
{
    /**
     * [number, label fr, label en]
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function accounts(): array
    {
        return [
            ['1', 'Comptes de ressources durables', 'Long-term resources'],
            ['2', 'Comptes d’actif immobilisé', 'Fixed assets'],
            ['3', 'Comptes de stocks', 'Inventories'],
            ['4', 'Comptes de tiers', 'Third-party accounts'],
            ['5', 'Comptes de trésorerie', 'Cash and cash equivalents'],
            ['6', 'Comptes de charges des activités ordinaires', 'Expenses of ordinary activities'],
            ['7', 'Comptes de produits des activités ordinaires', 'Income of ordinary activities'],
            ['8', 'Comptes des autres charges et des autres produits', 'Other expenses and other income'],
            ['9', 'Comptes des engagements hors bilan et comptabilité analytique', 'Off-balance-sheet commitments and cost accounting'],

            ['10', 'Capital', 'Capital'],
            ['101', 'Capital social', 'Share capital'],
            ['104', 'Primes liées au capital social', 'Share premiums'],
            ['105', 'Écarts de réévaluation', 'Revaluation differences'],
            ['11', 'Réserves', 'Reserves'],
            ['111', 'Réserve légale', 'Legal reserve'],
            ['112', 'Réserves statutaires ou contractuelles', 'Statutory reserves'],
            ['118', 'Autres réserves', 'Other reserves'],
            ['12', 'Report à nouveau', 'Retained earnings'],
            ['121', 'Report à nouveau créditeur', 'Retained earnings, credit'],
            ['129', 'Report à nouveau débiteur', 'Retained earnings, debit'],
            ['13', 'Résultat net de l’exercice', 'Net result of the year'],
            ['131', 'Résultat net : bénéfice', 'Net result: profit'],
            ['139', 'Résultat net : perte', 'Net result: loss'],
            ['14', 'Subventions d’investissement', 'Investment grants'],
            ['16', 'Emprunts et dettes assimilées', 'Borrowings and similar debts'],
            ['162', 'Emprunts et dettes auprès des établissements de crédit', 'Borrowings from credit institutions'],
            ['19', 'Provisions pour risques et charges', 'Provisions for risks and charges'],

            ['21', 'Immobilisations incorporelles', 'Intangible assets'],
            ['22', 'Terrains', 'Land'],
            ['23', 'Bâtiments, installations techniques et agencements', 'Buildings, installations and fittings'],
            ['24', 'Matériel, mobilier et actifs biologiques', 'Equipment, furniture and biological assets'],
            ['244', 'Matériel et mobilier de bureau', 'Office equipment and furniture'],
            ['245', 'Matériel de transport', 'Transport equipment'],
            ['28', 'Amortissements', 'Accumulated depreciation'],
            ['29', 'Dépréciations des immobilisations', 'Impairment of fixed assets'],

            ['31', 'Marchandises', 'Goods for resale'],
            ['32', 'Matières premières et fournitures liées', 'Raw materials and related supplies'],
            ['33', 'Autres approvisionnements', 'Other supplies'],
            ['36', 'Produits finis', 'Finished goods'],
            ['39', 'Dépréciations des stocks', 'Impairment of inventories'],

            ['40', 'Fournisseurs et comptes rattachés', 'Suppliers and related accounts'],
            ['401', 'Fournisseurs, dettes en compte', 'Suppliers, accounts payable'],
            ['408', 'Fournisseurs, factures non parvenues', 'Suppliers, invoices not received'],
            ['409', 'Fournisseurs débiteurs', 'Suppliers, debit balances'],
            ['41', 'Clients et comptes rattachés', 'Customers and related accounts'],
            ['411', 'Clients', 'Customers'],
            ['416', 'Créances clients litigieuses ou douteuses', 'Doubtful customer receivables'],
            ['418', 'Clients, produits à recevoir', 'Customers, income to receive'],
            ['419', 'Clients créditeurs', 'Customers, credit balances'],
            ['42', 'Personnel', 'Staff'],
            ['421', 'Personnel, avances et acomptes', 'Staff, advances'],
            ['422', 'Personnel, rémunérations dues', 'Staff, salaries due'],
            ['43', 'Organismes sociaux', 'Social security bodies'],
            ['431', 'Sécurité sociale', 'Social security'],
            ['44', 'État et collectivités publiques', 'State and public authorities'],
            ['441', 'État, impôt sur les bénéfices', 'State, income tax'],
            ['4411', 'État, impôt sur les bénéfices', 'State, income tax'],
            ['443', 'État, TVA facturée', 'State, output VAT'],
            ['444', 'État, TVA due ou crédit de TVA', 'State, VAT due or VAT credit'],
            ['445', 'État, TVA récupérable', 'State, input VAT'],
            ['4451', 'TVA récupérable sur immobilisations', 'Input VAT on fixed assets'],
            ['4452', 'TVA récupérable sur achats', 'Input VAT on purchases'],
            ['4454', 'TVA récupérable sur services extérieurs', 'Input VAT on external services'],
            ['447', 'État, impôts retenus à la source', 'State, withholding taxes'],
            ['46', 'Associés et groupe', 'Members and group'],
            ['462', 'Associés, comptes courants', 'Members, current accounts'],
            ['465', 'Associés, dividendes à payer', 'Members, dividends payable'],
            ['47', 'Débiteurs et créditeurs divers', 'Sundry debtors and creditors'],
            ['471', 'Débiteurs et créditeurs divers', 'Sundry debtors and creditors'],
            ['476', 'Charges constatées d’avance', 'Prepaid expenses'],
            ['477', 'Produits constatés d’avance', 'Deferred income'],

            ['50', 'Titres de placement', 'Short-term investments'],
            ['51', 'Valeurs à encaisser', 'Items for collection'],
            ['52', 'Banques', 'Banks'],
            ['521', 'Banques locales', 'Local banks'],
            ['5211', 'Banque locale, compte principal', 'Local bank, main account'],
            ['53', 'Établissements financiers et assimilés', 'Financial institutions'],
            ['55', 'Instruments de monnaie électronique', 'Electronic money instruments'],
            ['551', 'Monnaie électronique', 'Electronic money'],
            ['5511', 'Monnaie électronique : Wave', 'Electronic money: Wave'],
            ['5512', 'Monnaie électronique : Orange Money', 'Electronic money: Orange Money'],
            ['5513', 'Monnaie électronique : MTN MoMo', 'Electronic money: MTN MoMo'],
            ['57', 'Caisse', 'Cash'],
            ['571', 'Caisse siège', 'Head office cash'],
            ['58', 'Régies d’avances, accréditifs et virements internes', 'Imprest accounts and internal transfers'],
            ['585', 'Virements de fonds', 'Fund transfers'],

            ['60', 'Achats et variations de stocks', 'Purchases and stock variations'],
            ['601', 'Achats de marchandises', 'Purchases of goods'],
            ['602', 'Achats de matières premières et fournitures liées', 'Purchases of raw materials'],
            ['604', 'Achats stockés de matières et fournitures consommables', 'Purchases of stored consumables'],
            ['605', 'Autres achats', 'Other purchases'],
            ['61', 'Transports', 'Transport'],
            ['62', 'Services extérieurs A', 'External services A'],
            ['622', 'Locations et charges locatives', 'Rents and rental charges'],
            ['624', 'Entretien, réparations et maintenance', 'Maintenance and repairs'],
            ['625', 'Primes d’assurance', 'Insurance premiums'],
            ['627', 'Publicité, publications, relations publiques', 'Advertising and public relations'],
            ['628', 'Frais de télécommunications', 'Telecommunication costs'],
            ['63', 'Services extérieurs B', 'External services B'],
            ['631', 'Frais bancaires', 'Bank charges'],
            ['632', 'Rémunérations d’intermédiaires et de conseils', 'Intermediary and consultancy fees'],
            ['633', 'Frais de formation du personnel', 'Staff training costs'],
            ['64', 'Impôts et taxes', 'Taxes'],
            ['641', 'Impôts et taxes directs', 'Direct taxes'],
            ['645', 'Impôts et taxes indirects', 'Indirect taxes'],
            ['65', 'Autres charges', 'Other expenses'],
            ['651', 'Pertes sur créances clients et autres débiteurs', 'Losses on receivables'],
            ['658', 'Charges diverses', 'Sundry expenses'],
            ['66', 'Charges de personnel', 'Staff costs'],
            ['661', 'Rémunérations directes versées au personnel national', 'Direct pay to national staff'],
            ['664', 'Charges sociales', 'Social charges'],
            ['67', 'Frais financiers et charges assimilées', 'Financial expenses'],
            ['671', 'Intérêts des emprunts', 'Interest on borrowings'],
            ['68', 'Dotations aux amortissements', 'Depreciation charges'],
            ['69', 'Dotations aux provisions et aux dépréciations', 'Provision and impairment charges'],

            ['70', 'Ventes', 'Sales'],
            ['701', 'Ventes de marchandises', 'Sales of goods'],
            ['702', 'Ventes de produits finis', 'Sales of finished goods'],
            ['704', 'Ventes de produits résiduels', 'Sales of residual products'],
            ['705', 'Travaux facturés', 'Invoiced works'],
            ['706', 'Services vendus', 'Services sold'],
            ['707', 'Produits accessoires', 'Ancillary income'],
            ['71', 'Subventions d’exploitation', 'Operating grants'],
            ['75', 'Autres produits', 'Other income'],
            ['754', 'Produits des cessions courantes d’immobilisations', 'Proceeds from current disposals'],
            ['758', 'Produits divers', 'Sundry income'],
            ['77', 'Revenus financiers et produits assimilés', 'Financial income'],
            ['771', 'Intérêts de prêts et créances diverses', 'Interest on loans and receivables'],
            ['78', 'Transferts de charges', 'Expense transfers'],
            ['79', 'Reprises de provisions et de dépréciations', 'Provision and impairment reversals'],

            ['81', 'Valeurs comptables des cessions d’immobilisations', 'Book value of disposed assets'],
            ['82', 'Produits des cessions d’immobilisations', 'Proceeds of disposed assets'],
            ['83', 'Charges hors activités ordinaires', 'Non-ordinary expenses'],
            ['84', 'Produits hors activités ordinaires', 'Non-ordinary income'],
            ['89', 'Impôts sur le résultat', 'Income taxes'],

            ['90', 'Engagements hors bilan', 'Off-balance-sheet commitments'],
            ['91', 'Contrepartie des engagements', 'Counterpart of commitments'],
        ];
    }

    /**
     * [code, label, type]
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function journals(): array
    {
        return [
            ['VT', 'Journal des ventes', 'sales'],
            ['AC', 'Journal des achats', 'purchases'],
            ['BQ', 'Journal de banque', 'bank'],
            ['MM', 'Journal de mobile money', 'mobile_money'],
            ['CA', 'Journal de caisse', 'cash'],
            ['OD', 'Journal des opérations diverses', 'misc'],
        ];
    }

    /**
     * The account type of a number: the one-digit headings cannot be posted to.
     */
    public static function typeOf(string $number): string
    {
        if (strlen($number) === 1) {
            return 'heading';
        }

        return match ($number[0]) {
            '4' => 'third_party',
            '5' => 'treasury',
            '6' => 'expense',
            '7' => 'revenue',
            default => 'general',
        };
    }

    /**
     * Inserts what is missing (by number or code); never touches an existing row.
     *
     * @return array{accounts: int, journals: int}
     */
    public static function seedMissing(): array
    {
        $now = now();
        $accounts = 0;
        $journals = 0;

        foreach (self::accounts() as [$number, $fr, $en]) {
            $accounts += DB::table('accounting_accounts')->insertOrIgnore([
                'number' => $number,
                'label' => $fr,
                'label_en' => $en,
                'class' => (int) $number[0],
                'type' => self::typeOf($number),
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (self::journals() as [$code, $label, $type]) {
            $journals += DB::table('accounting_journals')->insertOrIgnore([
                'code' => $code,
                'label' => $label,
                'type' => $type,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return ['accounts' => $accounts, 'journals' => $journals];
    }
}
