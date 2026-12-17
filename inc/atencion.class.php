<?php

/**
 * Estado "Nuevo" hasta la primera respuesta del agente (fork Facil-Group).
 *
 * GLPI pasa un ticket a "En curso (asignada)" en cuanto tiene un agente asignado, y
 * marca "tomado en cuenta" con cualquier cambio de un tecnico o del cron. Con este
 * plugin el ticket se queda en "Nuevo" aunque tenga agente, y las dos cosas ocurren
 * cuando un usuario que no es solicitante publica su primer seguimiento al cliente
 * (o una solucion). Asi "Tiempo para tomar en cuenta" es el tiempo a la primera respuesta.
 */
class PluginRoundRobinAtencion {

    /** Marca de las actualizaciones que hace este plugin (no se filtran). */
    const FLAG = '_rr_primera_respuesta';

    /** Estado que venia en la entrada original del alta (antes de que GLPI lo calcule). */
    const PEDIDO = '_rr_estado_pedido';

    const NUEVO = 1;
    const EN_CURSO = 2;

    /**
     * Estado final del alta. GLPI pone "En curso" si el ticket nace con agente y nadie
     * pidio otro estado; en ese caso se deja en "Nuevo".
     *
     * @param int|null $pedido    Estado de la entrada original (null si no venia)
     * @param int      $calculado Estado despues de prepareInputForAdd
     * @param bool     $bloqueado Una regla fijo el estado (_do_not_compute_status)
     */
    public static function estadoAlta(?int $pedido, int $calculado, bool $bloqueado): int {
        if ($bloqueado || $calculado !== self::EN_CURSO) {
            return $calculado;
        }
        if ($pedido === null || $pedido === self::NUEVO) {
            return self::NUEVO;
        }
        return $calculado;
    }

    /**
     * Que hacer con la entrada de una actualizacion de un ticket que esta en "Nuevo".
     *
     * @return string 'quitar' (quitar el estado calculado por la asignacion),
     *                'bloquear' (impedir que GLPI lo calcule) o 'nada'
     */
    public static function estadoActualizacion(int $actual, ?int $pedido, bool $porAsignacion): string {
        if ($actual !== self::NUEVO) {
            return 'nada';
        }
        if ($porAsignacion && $pedido === self::EN_CURSO) {
            return 'quitar';
        }
        if ($pedido === null || $pedido === self::NUEVO) {
            return 'bloquear';
        }
        return 'nada';
    }

    /** Hook pre_item_add de Ticket: guarda el estado pedido. */
    public static function preAdd(CommonDBTM $item): void {
        if (!is_array($item->input)) {
            return;
        }
        $item->input[self::PEDIDO] = isset($item->input['status']) ? (int) $item->input['status'] : null;
    }

    /** Hook post_prepareadd de Ticket. */
    public static function postPrepareAdd(CommonDBTM $item): void {
        if (!is_array($item->input) || !isset($item->input['status'])) {
            return;
        }
        $bloqueado = !empty($item->input['_do_not_compute_status']);
        $item->input['status'] = self::estadoAlta(
            $item->input[self::PEDIDO] ?? null,
            (int) $item->input['status'],
            $bloqueado
        );
    }

    /** Hook pre_item_update de Ticket. */
    public static function preUpdate(CommonDBTM $item): void {
        if (!is_array($item->input) || !empty($item->input[self::FLAG])) {
            return;
        }

        // "Tomado en cuenta" solo lo marca la primera respuesta.
        $item->input['_do_not_compute_takeintoaccount'] = true;
        unset($item->input['takeintoaccount_delay_stat'], $item->input['takeintoaccountdate']);

        $accion = self::estadoActualizacion(
            (int) ($item->fields['status'] ?? 0),
            isset($item->input['status']) ? (int) $item->input['status'] : null,
            !empty($item->input['_from_assignment'])
        );
        if ($accion === 'quitar') {
            unset($item->input['status']);
        } elseif ($accion === 'bloquear') {
            $item->input['_do_not_compute_status'] = true;
        }
    }

    /** Hook item_add de ITILFollowup e ITILSolution. */
    public static function respuesta(CommonDBTM $item): void {
        if (($item->fields['itemtype'] ?? '') !== 'Ticket') {
            return;
        }
        $esSeguimiento = $item instanceof ITILFollowup;
        if ($esSeguimiento && !empty($item->fields['is_private'])) {
            return;
        }
        $uid = (int) ($item->fields['users_id'] ?? 0);
        if ($uid < 1) {
            return;
        }

        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $item->fields['items_id'])) {
            return;
        }
        if ($ticket->isUser(CommonITILActor::REQUESTER, $uid)) {
            return;
        }

        $cambios = [];
        if (!$ticket->isAlreadyTakenIntoAccount()) {
            $cambios['takeintoaccount_delay_stat'] = $ticket->computeTakeIntoAccountDelayStat();
            $cambios['takeintoaccountdate'] = $_SESSION['glpi_currenttime'];
        }
        $tieneAgente = $ticket->countUsers(CommonITILActor::ASSIGN) > 0
            || $ticket->countGroups(CommonITILActor::ASSIGN) > 0;
        if ($esSeguimiento && (int) $ticket->fields['status'] === self::NUEVO && $tieneAgente) {
            $cambios['status'] = self::EN_CURSO;
        }
        if ($cambios === []) {
            return;
        }

        $ticket->update($cambios + [
            'id'                              => $ticket->getID(),
            self::FLAG                        => true,
            '_do_not_compute_takeintoaccount' => true,
            '_disablenotif'                   => true,
        ]);
        PluginRoundRobinLogger::addDebug(__METHOD__ . ' - ticket #' . $ticket->getID() . ' atendido por ' . $uid);
    }
}
