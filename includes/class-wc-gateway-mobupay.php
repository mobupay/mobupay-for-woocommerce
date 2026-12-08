<?php

if (!defined('ABSPATH')) {
    exit;
}

use Mobupay\MobupayClient;
use Mobupay\Webhook;
use Mobupay\MobupayException;

/**
 * Passerelle de paiement Mobupay pour WooCommerce (PLAN-177 Phase 1).
 *
 * Flux : process_payment() cree une session Mobupay et redirige le client vers
 * la page hebergee ; la commande RESTE en "pending" (en attente de paiement).
 * Le statut final est pilote par le webhook signe (jamais par le retour navigateur).
 *
 * PLAN-1631 (BUG-00749) : process_payment() ne change AUCUN statut. Le passage en
 * "on-hold" qui s'y trouvait faisait envoyer par WooCommerce "Nouvelle commande" et
 * "Commande en attente", et sortait le stock, pour chaque panier abandonne. Ces effets
 * partent desormais a payment_complete(), au paiement confirme.
 *
 * 1.4.2 : handle_webhook() traite chaque commande SOUS un verrou nomme
 * MySQL. `payment.authorized` et `payment.captured` arrivent ensemble en capture
 * automatique, et chacun payait la commande : notes, courriels et sortie de stock en
 * double. Un `payment.failed` tardif ne touche plus une commande payee. Nouveau
 * reglage « Statut apres paiement » (par defaut WooCommerce, ou Terminee).
 */
class WC_Gateway_Mobupay extends WC_Payment_Gateway
{
    /**
     * Attente maximale du verrou d'une commande, en secondes. Sous les 10 s au bout
     * desquelles Mobupay abandonne une livraison : au-dela, il rejouerait de toute facon.
     */
    private const ATTENTE_VERROU = 5;

    /** Base de l'API selon l'environnement (test/live). */
    private string $apiBase;

    public function __construct()
    {
        $this->id = 'mobupay';
        $this->method_title = __('Mobupay', 'mobupay-for-woocommerce');
        $this->method_description = __('Paiement par carte via Mobupay. Le client paie sur une page hébergée sécurisée (widget Monext).', 'mobupay-for-woocommerce');
        $this->has_fields = false;
        $this->supports = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();

        $this->enabled = $this->get_option('enabled');
        $this->title = $this->get_option('title', __('Carte bancaire (Mobupay)', 'mobupay-for-woocommerce'));
        $this->description = $this->get_option('description', '');
        $this->apiBase = rtrim($this->get_option('api_base', 'https://api.mobupay.nc'), '/');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        // Endpoint webhook : https://maboutique/?wc-api=mobupay
        add_action('woocommerce_api_mobupay', [$this, 'handle_webhook']);
        // 1.4.2 — reglage « Statut apres paiement ».
        add_filter('woocommerce_payment_complete_order_status', [$this, 'statut_apres_paiement'], 10, 3);
    }

    /**
     * Statut d'une commande reglee par Mobupay une fois le paiement confirme.
     *
     * Ne touche QUE les commandes de cette passerelle : le filtre est global, et un
     * autre moyen de paiement de la boutique doit garder son propre comportement.
     *
     * @param string        $statut   Statut propose par WooCommerce.
     * @param int           $orderId
     * @param WC_Order|null $order
     */
    public function statut_apres_paiement($statut, $orderId, $order = null)
    {
        if (!$order instanceof WC_Order) {
            $order = wc_get_order($orderId);
        }
        if (!$order || $order->get_payment_method() !== $this->id) {
            return $statut;
        }
        return $this->get_option('order_status_after_payment', 'default') === 'completed' ? 'completed' : $statut;
    }

    /**
     * PLAN-598 lot B — apres l'enregistrement des reglages, on recupere le secret de
     * signature TOUT SEUL, avec la cle qui vient d'etre saisie.
     *
     * L'appel sert deux choses d'un coup : il pose le secret, et il PROUVE que la cle
     * est valide. Un marchand qui se trompe de cle, ou qui colle une cle de test en
     * croyant etre en production, l'apprend maintenant plutot qu'a sa premiere vente.
     *
     * Un echec ne bloque JAMAIS l'enregistrement : le reglage est deja ecrit quand on
     * arrive ici, et une API momentanement injoignable ne doit pas empecher un
     * marchand de configurer sa boutique. On avertit, et la prochaine sauvegarde
     * reessaiera.
     */
    public function process_admin_options(): bool
    {
        $saved = parent::process_admin_options();

        $key = $this->get_api_key();
        if ($key === '') {
            // Aucune cle pour le mode actif : rien a verifier, et le dire est plus
            // utile qu'un echec reseau incomprehensible.
            \WC_Admin_Settings::add_error(
                $this->is_test_mode()
                    ? __('Aucune clé API de test renseignée : la boutique ne pourra pas encaisser en mode test.', 'mobupay-for-woocommerce')
                    : __('Aucune clé API de production renseignée : la boutique ne pourra pas encaisser.', 'mobupay-for-woocommerce')
            );
            return $saved;
        }

        try {
            $secret = $this->client()->getSigningSecret();
        } catch (MobupayException $e) {
            $this->log('signing secret fetch failed: ' . $e->getMessage());
            \WC_Admin_Settings::add_error(
                __('Réglages enregistrés, mais Mobupay n\'a pas pu être contacté pour vérifier votre clé. Vérifiez la clé et réenregistrez.', 'mobupay-for-woocommerce')
            );
            return $saved;
        }

        if ($secret === '') {
            \WC_Admin_Settings::add_error(
                __('Réglages enregistrés, mais aucun secret de signature n\'a été renvoyé. Les paiements fonctionneront, mais les confirmations ne pourront pas être vérifiées.', 'mobupay-for-woocommerce')
            );
            return $saved;
        }

        $this->update_option('webhook_secret', $secret);
        \WC_Admin_Settings::add_message(
            $this->is_test_mode()
                ? __('Connexion à Mobupay vérifiée. Vous êtes en environnement de TEST : aucun paiement réel ne sera encaissé.', 'mobupay-for-woocommerce')
                : __('Connexion à Mobupay vérifiée. Vous êtes en environnement de PRODUCTION : les paiements seront réels.', 'mobupay-for-woocommerce')
        );

        return $saved;
    }

    /** True si on est en mode test (cle sk_test_*). */
    private function is_test_mode(): bool
    {
        return $this->get_option('test_mode') === 'yes';
    }

    /** Cle API active selon le mode. */
    private function get_api_key(): string
    {
        return trim((string) $this->get_option($this->is_test_mode() ? 'test_api_key' : 'live_api_key'));
    }

    private function client(): MobupayClient
    {
        // Transport via l'API HTTP WordPress (wp_remote_request), exigence du
        // repertoire wordpress.org (pas de cURL direct).
        return new MobupayClient($this->get_api_key(), $this->apiBase, 30, new Mobupay_WP_Http_Transport());
    }

    public function init_form_fields(): void
    {

        $this->form_fields = [
            'enabled' => [
                'title' => __('Activer / Désactiver', 'mobupay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Activer le paiement par carte Mobupay', 'mobupay-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Titre', 'mobupay-for-woocommerce'),
                'type' => 'text',
                'description' => __('Libellé affiché au client lors du paiement.', 'mobupay-for-woocommerce'),
                'default' => __('Carte bancaire (Mobupay)', 'mobupay-for-woocommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => __('Description', 'mobupay-for-woocommerce'),
                'type' => 'textarea',
                'default' => __('Vous serez redirigé vers une page sécurisée pour payer par carte.', 'mobupay-for-woocommerce'),
            ],
            'test_mode' => [
                'title' => __('Mode test (sandbox)', 'mobupay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Utiliser l\'environnement de test (clé sk_test_*)', 'mobupay-for-woocommerce'),
                'default' => 'yes',
                'description' => __('En mode test, aucun paiement réel n\'est encaissé.', 'mobupay-for-woocommerce'),
            ],
            'test_api_key' => [
                'title' => __('Clé API de test', 'mobupay-for-woocommerce'),
                'type' => 'password',
                'description' => __('Clé sk_test_* (espace marchand > Développeurs > Clés API).', 'mobupay-for-woocommerce'),
                'default' => '',
            ],
            'live_api_key' => [
                'title' => __('Clé API de production', 'mobupay-for-woocommerce'),
                'type' => 'password',
                'description' => __('Clé sk_live_* (disponible une fois votre dossier approuvé).', 'mobupay-for-woocommerce'),
                'default' => '',
            ],
            // 1.4.2 — statut de la commande une fois le paiement confirme.
            // Deux valeurs seulement : « en attente » ou un statut personnalise n'ont pas
            // de sens juste apres un paiement confirme. Applique par le filtre natif
            // `woocommerce_payment_complete_order_status` (cf. statut_apres_paiement()).
            'order_status_after_payment' => [
                'title' => __('Statut après paiement', 'mobupay-for-woocommerce'),
                'type' => 'select',
                'default' => 'default',
                'options' => [
                    'default' => __('Statut prévu par WooCommerce (En cours, ou Terminée pour des produits virtuels et téléchargeables)', 'mobupay-for-woocommerce'),
                    'completed' => __('Terminée', 'mobupay-for-woocommerce'),
                ],
                'description' => __('Statut donné à la commande quand Mobupay confirme le paiement. Avec « Terminée », le client reçoit le courriel de commande terminée au lieu de celui de commande en cours, et les extensions qui attendent ce statut se déclenchent. Pour des produits à expédier, ne choisissez « Terminée » que si l\'expédition est suivie ailleurs.', 'mobupay-for-woocommerce'),
            ],
            // PLAN-598 lot B — le champ « Secret de signature des webhooks » a ETE
            // RETIRE. Le marchand devait aller le chercher dans son espace et le
            // coller ici : deux secrets a saisir au lieu d'un, et une source d'erreur
            // silencieuse (un secret absent ou mal copie ne se voit qu'au premier
            // paiement, quand le webhook est rejete en 403 et que la commande reste
            // en attente). Le secret est desormais recupere automatiquement a
            // l'enregistrement des reglages, avec la seule cle API : celle-ci y donnait
            // deja acces, donc aucun droit nouveau n'est accorde.
            //
            // Il reste stocke sous la meme option `webhook_secret`, ce qui evite toute
            // migration : une boutique deja configuree continue de fonctionner avec le
            // secret qu'elle a, et le prochain enregistrement le rafraichit.
            'data_section' => [
                'title' => __('Données transmises à Mobupay', 'mobupay-for-woocommerce'),
                'type' => 'title',
                'description' => __('Ces réglages décident de ce que votre boutique transmet à chaque paiement. Tout est déduit automatiquement de la commande : vous n\'avez aucun champ à remplir. Les informations absentes du tunnel de commande sont simplement omises.', 'mobupay-for-woocommerce'),
            ],
            // PLAN-621 — multi-boutique. Facultatif, et il doit le rester : la voie
            // RECOMMANDEE est de rattacher la cle API a la boutique depuis l'espace
            // marchand, auquel cas ce champ n'a pas a etre rempli et le site est
            // reconnu tout seul. Ce champ sert le cas ou une meme cle equipe
            // plusieurs sites.
            'store_id' => [
                'title' => __('Boutique Mobupay', 'mobupay-for-woocommerce'),
                'type' => 'text',
                'default' => '',
                'placeholder' => __('Laisser vide dans la plupart des cas', 'mobupay-for-woocommerce'),
                'description' => __('Code de la boutique Mobupay à laquelle rattacher les paiements de ce site (par exemple PAITA). À remplir uniquement si la même clé API équipe plusieurs sites : sinon, rattachez la clé à sa boutique depuis votre espace marchand et laissez ce champ vide.', 'mobupay-for-woocommerce'),
            ],
            'send_order_details' => [
                'title' => __('Détail de la commande', 'mobupay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Transmettre les articles, les taxes, les frais de port et les remises', 'mobupay-for-woocommerce'),
                'default' => 'yes',
                'description' => __('Le client voit le récapitulatif de son panier sur la page de paiement, et vos factures Mobupay détaillent chaque ligne au lieu d\'afficher une ligne unique.', 'mobupay-for-woocommerce'),
            ],
            'send_customer_details' => [
                'title' => __('Coordonnées du client', 'mobupay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Transmettre nom, adresse, téléphone et adresse de livraison', 'mobupay-for-woocommerce'),
                'default' => 'yes',
                'description' => __('Nécessaire pour qu\'une facture porte les mentions obligatoires. Sans ces informations, une facture ne peut pas être émise.', 'mobupay-for-woocommerce'),
            ],
            'invoicing' => [
                'title' => __('Facture Mobupay', 'mobupay-for-woocommerce'),
                'type' => 'select',
                'default' => 'no',
                'options' => [
                    'no' => __('Ne pas établir de facture', 'mobupay-for-woocommerce'),
                    'yes' => __('Établir une facture pour chaque paiement', 'mobupay-for-woocommerce'),
                    'yes_send' => __('Établir une facture et l\'envoyer au client', 'mobupay-for-woocommerce'),
                ],
                'description' => __('Demande l\'émission d\'une facture Mobupay à chaque encaissement. Exige les coordonnées du client ci-dessus. Si une facture ne peut pas être établie, le paiement aboutit quand même et l\'anomalie est journalisée.', 'mobupay-for-woocommerce'),
            ],
            // La nature de l'operation est une MENTION OBLIGATOIRE de la facture
            // (decret 2022-1299). Mobupay ne la devine pas : biens et services ne
            // portent pas les memes mentions, et une facture emise ne se corrige
            // que par un avoir. Sans ce reglage, toute facture demandee restait
            // un brouillon a completer a la main, ce qui vidait de son sens le
            // reglage precedent.
            'operation_type' => [
                'title' => __('Nature de l\'opération', 'mobupay-for-woocommerce'),
                'type' => 'select',
                'default' => 'GOODS',
                'options' => [
                    'GOODS' => __('Livraison de biens', 'mobupay-for-woocommerce'),
                    'SERVICES' => __('Prestation de services', 'mobupay-for-woocommerce'),
                    'MIXED' => __('Les deux', 'mobupay-for-woocommerce'),
                ],
                'description' => __('Mention obligatoire de la facture. Une boutique qui vend des produits laisse « Livraison de biens ». Choisissez « Les deux » si vos commandes mêlent produits et prestations.', 'mobupay-for-woocommerce'),
            ],
            'api_base' => [
                'title' => __('Base API', 'mobupay-for-woocommerce'),
                'type' => 'text',
                'description' => __('Avancé. Ne modifier que sur instruction du support Mobupay.', 'mobupay-for-woocommerce'),
                'default' => 'https://api.mobupay.nc',
                'desc_tip' => true,
            ],
        ];
    }

    /**
     * Cree la session de paiement Mobupay et redirige le client.
     *
     * @param int $order_id
     * @return array{result:string, redirect?:string}
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            wc_add_notice(__('Commande introuvable.', 'mobupay-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        $currency = $order->get_currency();
        $amount = $this->to_minor_units((float) $order->get_total(), $currency);

        $order_key = (string) $order->get_order_key();
        $opts = ['externalId' => (string) $order->get_id()];               // cle de rapprochement
        $email = $order->get_billing_email();
        if ($email) {
            $opts['email'] = $email;                                       // omis si absent (l'API n'accepte pas null)
        }

        // PLAN-621 — boutique emettrice. Champ de PREMIER NIVEAU : le SDK fusionne
        // `$opts` a la racine du corps. Le mettre dans `order` serait invisible,
        // le schema de commande supprimant les cles inconnues sans rien dire.
        $storeId = trim((string) $this->get_option('store_id', ''));
        if ($storeId !== '') {
            $opts['storeId'] = $storeId;
        }

        // PLAN-581 — detail de commande et coordonnees client. Tout est deduit de
        // la commande WooCommerce : aucun champ a saisir cote marchand. Ce qui
        // manque dans le tunnel est omis, jamais envoye vide.
        $built = Mobupay_Order_Payload::build(
            $order,
            $this->get_option('send_order_details', 'yes') === 'yes',
            $this->get_option('send_customer_details', 'yes') === 'yes',
            (string) $this->get_option('invoicing', 'no'),
            (string) $this->get_option('operation_type', 'GOODS')
        );
        foreach ($built['notes'] as $note) {
            $this->log('order payload: ' . $note);
        }

        $idempotencyKey = 'wc-' . $order->get_id() . '-' . $order_key;
        $redirectUrl = $this->get_return_url($order);                       // retour client (page "merci")
        $notificationUrl = add_query_arg('wc-api', 'mobupay', home_url('/')); // webhook

        try {
            $session = $this->client()->createCheckoutSession(
                $built['order'],
                $redirectUrl,
                $notificationUrl,
                $opts,
                // Idempotency-Key : stable par tentative de paiement -> un rejeu reseau
                // ne cree pas 2 paiements. On inclut order_key (rouvert si echec).
                $idempotencyKey
            );
        } catch (MobupayException $e) {
            // UN PAIEMENT NE DOIT JAMAIS ECHOUER POUR UN MOTIF DE FACTURATION.
            // Si l'API refuse faute de mentions obligatoires, on retente une fois
            // sans la demande de facture : le marchand encaisse, et l'anomalie
            // reste dans le journal pour qu'il la corrige. Refuser la vente serait
            // le pire des deux maux.
            $retried = null;
            if (self::is_invoicing_error($e) && isset($built['order']['invoicing'])) {
                $fallback = $built['order'];
                unset($fallback['invoicing']);
                $this->log('invoicing refused by API, retrying without it: ' . $e->getMessage());
                try {
                    $retried = $this->client()->createCheckoutSession(
                        $fallback,
                        $redirectUrl,
                        $notificationUrl,
                        $opts,
                        $idempotencyKey
                    );
                    $order->add_order_note(__('Paiement Mobupay accepté, mais la facture n\'a pas pu être demandée : les coordonnées du client sont incomplètes.', 'mobupay-for-woocommerce'));
                    // La note de commande ne suffit pas, personne ne relit les notes
                    // d'une commande payee : on alerte aussi dans l'administration.
                    if (class_exists('Mobupay_Admin_Notices')) {
                        Mobupay_Admin_Notices::flag_invoicing_incomplete((int) $order->get_id(), $e->getMessage());
                    }
                } catch (MobupayException $inner) {
                    $this->log('retry without invoicing also failed: ' . $inner->getMessage());
                }
            }
            if ($retried === null) {
                $this->log('createCheckoutSession failed: ' . $e->getMessage());
                wc_add_notice(__('Le paiement n\'a pas pu être initialisé. Réessayez.', 'mobupay-for-woocommerce'), 'error');
                return ['result' => 'failure'];
            }
            $session = $retried;
        }

        // Memorise l'id de paiement Mobupay pour le rapprochement / refund.
        $order->update_meta_data('_mobupay_payment_id', $session['paymentId'] ?? '');
        // La commande reste "pending" : aucun courriel, aucune sortie de stock avant la
        // notification signee (PLAN-1631). Une note ne change pas le statut.
        $order->add_order_note(__('Redirection vers la page de paiement Mobupay.', 'mobupay-for-woocommerce'));
        $order->save();

        return [
            'result' => 'success',
            'redirect' => $session['checkoutUrl'] ?? $this->get_return_url($order),
        ];
    }

    /**
     * Recoit les webhooks Mobupay (payment.*). Verifie la signature puis met a
     * jour la commande. Le webhook est la SOURCE DE VERITE (le retour navigateur
     * ne fait qu'afficher "paiement en cours de confirmation").
     */
    public function handle_webhook(): void
    {
        // Corps BRUT requis : la signature HMAC est calculee sur les octets
        // exacts de la requete, toute re-serialisation l'invaliderait.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- verifie par HMAC ci-dessous (Webhook::verify).
        $payload = file_get_contents('php://input');
        $secret = trim((string) $this->get_option('webhook_secret'));
        $headers = $this->request_headers();

        try {
            $event = Webhook::verify((string) $payload, $headers, $secret);
        } catch (MobupayException $e) {
            // PLAN-598 lot B — le secret a pu etre fait tourner cote Mobupay, ou n'avoir
            // jamais ete pose (boutique configuree avant cette version). On le redemande
            // UNE fois, puis on rejoue la verification.
            //
            // Garde anti-boucle obligatoire : sans elle, n'importe qui pourrait
            // declencher un appel sortant a chaque requete forgee envoyee sur cette URL,
            // qui est publique. Une tentative toutes les dix minutes au plus.
            $retried = null;
            if (false === get_transient('mobupay_secret_refetch_lock') && $this->get_api_key() !== '') {
                set_transient('mobupay_secret_refetch_lock', 1, 10 * MINUTE_IN_SECONDS);
                try {
                    $fresh = $this->client()->getSigningSecret();
                    if ($fresh !== '' && $fresh !== $secret) {
                        $this->update_option('webhook_secret', $fresh);
                        $this->log('signing secret refreshed after a rejected webhook');
                        $retried = Webhook::verify((string) $payload, $headers, $fresh);
                    }
                } catch (MobupayException $inner) {
                    $this->log('signing secret refetch failed: ' . $inner->getMessage());
                }
            }
            if ($retried === null) {
                $this->log('Webhook rejected: ' . $e->getMessage());
                status_header(403);
                exit;
            }
            $event = $retried;
        }

        $data = $event['data'] ?? [];
        // externalId = id de commande WooCommerce pose par process_payment().
        $orderId = isset($data['externalId']) ? absint($data['externalId']) : 0;
        if ($orderId <= 0) {
            status_header(200); // rien a faire, mais on acquitte pour stopper les retries
            exit;
        }

        // VERROU PAR COMMANDE (1.4.2). En capture automatique, Mobupay emet
        // `payment.authorized` et `payment.captured` dans le meme souffle, et les livre
        // en parallele : deux evenements DIFFERENTS, que l'anti-doublon par identifiant
        // ne separe pas. Sans verrou, les deux voyaient la commande « non payee » et
        // appelaient chacun `payment_complete()`, qui teste le statut EN MEMOIRE : notes,
        // courriels « Nouvelle commande » et « Commande en cours » en double, stock sorti
        // deux fois (mesure sur le harnais : 20 commandes sur 20, 39 unites pour 20).
        //
        // La commande n'est chargee qu'APRES le verrou : un chargement anterieur
        // remplirait le cache memoire de la requete, et la relecture rendrait cette
        // photo perimee. Les deux evenements restent capables de marquer la commande
        // payee : le parcours « carte enregistree » n'emet que `payment.authorized`.
        $verrou = $this->prendre_verrou_commande($orderId);
        if ($verrou === 'occupe') {
            // Une autre livraison traite cette commande depuis plus de ATTENTE_VERROU
            // secondes. 503 : Mobupay rejoue plus tard, et la commande sera alors a jour.
            // Repondre 200 perdrait l'evenement si l'autre livraison echouait.
            $this->log('webhook: order ' . $orderId . ' locked by another delivery, retry requested');
            $code = 503;
        } else {
            // Aucun `exit` ni `status_header` avant le `finally` : PHP n'execute pas un
            // `finally` traverse par `exit`, et une connexion MySQL persistante
            // garderait alors le verrou au-dela de la requete.
            try {
                $code = $this->traiter_evenement($orderId, $event);
            } finally {
                $this->rendre_verrou_commande($orderId, $verrou);
            }
        }

        status_header($code);
        exit;
    }

    /**
     * Applique un evenement a sa commande. Appele SOUS le verrou de la commande.
     *
     * @param array<string,mixed> $event
     * @return int Code HTTP a rendre a Mobupay.
     */
    private function traiter_evenement(int $orderId, array $event): int
    {
        $data = $event['data'] ?? [];
        $order = wc_get_order($orderId);
        if (!$order) {
            return 200; // rien a faire, mais on acquitte pour stopper les retries
        }

        // Idempotence cote receiver : on ignore un event deja traite.
        $eventId = (string) ($event['id'] ?? '');
        // array_filter : un meta vide donne ('') apres cast, ce qui laissait une
        // entree vide en tete de la liste anti-doublon a chaque premiere reception.
        $processed = array_values(array_filter((array) $order->get_meta('_mobupay_processed_events')));
        if ($eventId !== '' && in_array($eventId, $processed, true)) {
            return 200;
        }

        switch ($event['type'] ?? '') {
            case 'payment.captured':
            case 'payment.authorized':
                if (!$order->is_paid()) {
                    $order->payment_complete($data['paymentId'] ?? '');
                    $order->add_order_note(__('Paiement Mobupay confirmé.', 'mobupay-for-woocommerce'));
                }
                break;
            case 'payment.failed':
                // 1.4.2 : un echec tardif (rejeu d'une premiere tentative refusee, alors
                // que la seconde a abouti) faisait d'une commande payee une commande
                // echouee.
                if (!$order->is_paid()) {
                    $order->update_status('failed', __('Paiement Mobupay refusé.', 'mobupay-for-woocommerce'));
                }
                break;
            case 'payment.expired':
            case 'payment.cancelled':
                if (!$order->is_paid()) {
                    $order->update_status('cancelled', __('Paiement Mobupay abandonné / expiré.', 'mobupay-for-woocommerce'));
                }
                break;
            case 'payment.partially_refunded':
            case 'payment.refunded':
                // Plusieurs remboursements partiels sont possibles, jusqu'au total : la
                // note dit CE remboursement, le cumul et ce qui reste, dans la devise de
                // la commande. Jamais `amount`, qui est en centimes d'euro internes.
                // `payment.refunded` part quand le paiement est solde, y compris par un
                // dernier remboursement partiel.
                $order->add_order_note($this->refund_note($data, $order->get_currency(), ($event['type'] ?? '') === 'payment.refunded'));
                break;
        }

        if ($eventId !== '') {
            $processed[] = $eventId;
            $order->update_meta_data('_mobupay_processed_events', array_slice($processed, -50));
            $order->save();
        }

        return 200;
    }

    /**
     * Prend le verrou nomme MySQL de la commande (GET_LOCK), en attendant au plus
     * ATTENTE_VERROU secondes.
     *
     * Le nom porte la base et le prefixe des tables : un verrou nomme vaut pour tout le
     * serveur MySQL, et deux boutiques hebergees sur la meme instance ne doivent pas
     * s'attendre l'une l'autre. Il reste sous la limite de 64 caracteres.
     *
     * @return string 'obtenu', 'occupe' (delai depasse) ou 'indisponible' (base sans
     *                verrou nomme, ou erreur : on traite alors sans verrou, comme en
     *                1.4.1, plutot que de condamner toutes les commandes).
     */
    private function prendre_verrou_commande(int $orderId): string
    {
        global $wpdb;
        $avant = $wpdb->suppress_errors(true);
        $r = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->nom_verrou_commande($orderId), self::ATTENTE_VERROU));
        $wpdb->suppress_errors($avant);

        if ((string) $r === '1') {
            return 'obtenu';
        }
        if ((string) $r === '0') {
            return 'occupe';
        }
        $this->log('webhook: named lock unavailable (' . ($wpdb->last_error ?: 'NULL') . '), processing order ' . $orderId . ' without lock');
        return 'indisponible';
    }

    private function rendre_verrou_commande(int $orderId, string $verrou): void
    {
        if ($verrou !== 'obtenu') {
            return;
        }
        global $wpdb;
        $avant = $wpdb->suppress_errors(true);
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->nom_verrou_commande($orderId)));
        $wpdb->suppress_errors($avant);
    }

    /**
     * Nom du verrou nomme d'une commande : `mobupay_wc_<12 hex>_<id>`, 44 caracteres au
     * plus, sous la limite MySQL de 64.
     *
     * L'empreinte est un HMAC de la base et du prefixe des tables, CLE PAR LE SEL DE
     * L'INSTALLATION (wp_salt). Un verrou nomme vaut pour tout le serveur MySQL : avec
     * une empreinte calculee sur les seules valeurs devinables (base, prefixe `wp_`), un
     * voisin d'hebergement mutualise pourrait tenir les verrous de nos commandes et faire
     * repondre 503 a toutes nos notifications jusqu'a l'abandon des renvois (PLAN-1765,
     * SEC-1). Le sel reste stable d'une requete a l'autre : le nom aussi.
     */
    private function nom_verrou_commande(int $orderId): string
    {
        global $wpdb;
        $base = defined('DB_NAME') ? (string) DB_NAME : '';
        $empreinte = hash_hmac('sha256', $base . '|' . $wpdb->prefix, wp_salt('auth'));
        return 'mobupay_wc_' . substr($empreinte, 0, 12) . '_' . $orderId;
    }

    /**
     * Remboursement depuis le back-office WooCommerce.
     *
     * @param int        $order_id
     * @param float|null $amount
     * @param string     $reason
     * @return bool|WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('mobupay_refund', __('Commande introuvable.', 'mobupay-for-woocommerce'));
        }
        $paymentId = (string) $order->get_meta('_mobupay_payment_id');
        if ($paymentId === '') {
            return new WP_Error('mobupay_refund', __('Identifiant de paiement Mobupay absent.', 'mobupay-for-woocommerce'));
        }

        // `$minor` est dans la devise D'ORIGINE de la commande : des francs en XPF,
        // des centimes en EUR. C'est ce que l'API attend sous `amountCents`.
        $minor = $amount !== null ? $this->to_minor_units((float) $amount, $order->get_currency()) : null;
        try {
            // Le motif saisi par le marchand dans WooCommerce etait jete : il part
            // desormais dans le journal d'audit Mobupay.
            $this->client()->refund($paymentId, $minor, $reason !== '' ? $reason : null);
        } catch (MobupayException $e) {
            $this->log('refund failed: ' . $e->getMessage());
            return new WP_Error('mobupay_refund', $e->getMessage());
        }
        return true;
    }

    /** Convertit un montant decimal en unite mineure attendue par l'API (centimes EUR ; XPF sans decimale). */
    /**
     * Vrai si l'API a refuse pour un motif de FACTURATION et non de paiement.
     * Le corps d'erreur porte un `code` metier ecrit pour etre lu.
     */
    private static function is_invoicing_error(MobupayException $e): bool
    {
        $body = $e->getResponseBody();
        $code = is_array($body) && isset($body['code']) ? (string) $body['code'] : '';
        return strpos($code, 'INVOICING') !== false || strpos($code, 'BILLING') !== false;
    }

    /**
     * Note de commande d'un remboursement Mobupay, montants dans la devise d'origine.
     *
     * Un remboursement lance depuis WooCommerce declenche aussi cet evenement : la note
     * le confirme, elle ne cree AUCUN remboursement WooCommerce (il existe deja). Un
     * remboursement fait depuis l'espace marchand Mobupay n'est signale que par elle.
     */
    private function refund_note(array $data, string $currency, bool $solde): string
    {
        $fmt = function ($minor) use ($currency) {
            if ($minor === null || $minor === '') {
                return null;
            }
            $value = strtoupper($currency) === 'XPF' ? (float) $minor : ((float) $minor) / 100;
            return wc_price($value, ['currency' => $currency]);
        };
        $ce = $fmt($data['refundOriginalAmount'] ?? null);
        $cumul = $fmt($data['totalRefundedOriginalAmount'] ?? null);
        $reste = $fmt($data['remainingOriginalAmount'] ?? null);
        if ($ce === null) {
            return $solde
                ? __('Remboursement Mobupay enregistré : paiement intégralement remboursé.', 'mobupay-for-woocommerce')
                : __('Remboursement partiel Mobupay enregistré.', 'mobupay-for-woocommerce');
        }
        if ($solde) {
            /* translators: 1: montant de ce remboursement, 2: cumul rembourse */
            return sprintf(__('Remboursement Mobupay de %1$s enregistré. Paiement intégralement remboursé (%2$s).', 'mobupay-for-woocommerce'), $ce, (string) $cumul);
        }
        /* translators: 1: montant de ce remboursement, 2: cumul rembourse, 3: reste remboursable */
        return sprintf(__('Remboursement partiel Mobupay de %1$s enregistré. Total remboursé : %2$s, reste remboursable : %3$s.', 'mobupay-for-woocommerce'), $ce, (string) $cumul, (string) $reste);
    }

    private function to_minor_units(float $amount, string $currency): int
    {
        $factor = strtoupper($currency) === 'XPF' ? 1 : 100;
        return (int) round($amount * $factor);
    }

    /** Recupere les headers de la requete entrante (compatibilite hors getallheaders). */
    private function request_headers(): array
    {
        if (function_exists('getallheaders')) {
            $all = getallheaders() ?: [];
            $headers = [];
            foreach ($all as $name => $value) {
                $headers[(string) $name] = sanitize_text_field((string) $value);
            }
            return $headers;
        }
        $headers = [];
        foreach (wp_unslash($_SERVER) as $key => $value) {
            if (is_string($value) && strpos($key, 'HTTP_') === 0) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = sanitize_text_field($value);
            }
        }
        return $headers;
    }

    private function log(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning($message, ['source' => 'mobupay']);
        }
    }
}
