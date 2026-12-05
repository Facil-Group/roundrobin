<?php

/**
 * -------------------------------------------------------------------------
 * RoundRobin plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of RoundRobin GLPI Plugin.
 *
 * RoundRobin is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * RoundRobin is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with RoundRobin. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2022 by initiativa s.r.l. - http://www.initiativa.it
 * @license   GPLv3 https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://github.com/initiativa/roundrobin
 * -------------------------------------------------------------------------
 */

// Dependencies are loaded by hook.php
require_once __DIR__ . '/rotation.class.php';

class PluginRoundRobinTicketHookHandler extends CommonDBTM implements IPluginRoundRobinHookItemHandler {

    protected $DB;
    protected $rrAssignmentsEntity;

    public function __construct() {
        global $DB;

        $this->DB = $DB;
        $this->rrAssignmentsEntity = new PluginRoundRobinRRAssignmentsEntity();
    }

    public function itemAdded(CommonDBTM $item) {
        PluginRoundRobinLogger::addDebug(__METHOD__ . " - Item Type: " . $item->getType());
        if ($item->getType() !== 'Ticket') {
            return;
        }
        PluginRoundRobinLogger::addDebug(__METHOD__ . " - TicketId: " . $this->getTicketId($item));
        PluginRoundRobinLogger::addDebug(__METHOD__ . " - CategoryId: " . $this->getTicketCategory($item));
        // Assignment is done in the item_add hook (plugin_roundrobin_assign_ticket_direct)
        // This method is kept for compatibility but assignment already happened
    }

    protected function getTicketId(CommonDBTM $item) {
        return $item->fields['id'];
    }

    protected function getTicketCategory(CommonDBTM $item) {
        return $item->fields['itilcategories_id'];
    }

    /**
     * Get group members for a category using DB->request()
     */
    public function getGroupsUsersByCategory($categoryId) {
        // Get category group
        $categoryResult = $this->DB->request([
            'SELECT' => ['c.id', 'c.name', 'c.completename', 'c.groups_id'],
            'FROM' => 'glpi_itilcategories AS c',
            'WHERE' => ['c.id' => (int)$categoryId]
        ]);
        
        $categoryData = $categoryResult->current();
        if (!$categoryData || empty($categoryData['groups_id'])) {
            return [];
        }
        
        $groupId = $categoryData['groups_id'];
        
        // Get group info
        $groupResult = $this->DB->request([
            'SELECT' => ['id', 'name'],
            'FROM' => 'glpi_groups',
            'WHERE' => ['id' => (int)$groupId]
        ]);
        
        $groupData = $groupResult->current();
        if (!$groupData) {
            return [];
        }
        
        // Get group users - filter only active users
        $usersResult = $this->DB->request([
            'SELECT' => [
                'gu.id AS UserGroupId',
                'gu.users_id AS UserId',
                'u.name AS Username',
                'u.firstname AS UserFirstname',
                'u.realname AS UserRealname'
            ],
            'FROM' => 'glpi_groups_users AS gu',
            'INNER JOIN' => [
                'glpi_users AS u' => [
                    'ON' => [
                        'gu' => 'users_id',
                        'u' => 'id'
                    ]
                ]
            ],
            'WHERE' => [
                'gu.groups_id' => (int)$groupId,
                'u.is_active' => 1,
                'u.is_deleted' => 0
            ],
            'ORDER' => 'u.id ASC, gu.id ASC'
        ]);
        
        $resultArray = [];
        foreach ($usersResult as $row) {
            $row['Category'] = $categoryData['name'];
            $row['CategoryCompleteName'] = $categoryData['completename'];
            $row['Group'] = $groupData['name'];
            $resultArray[] = $row;
        }
        
        PluginRoundRobinLogger::addDebug(__METHOD__ . ' - member count: ' . count($resultArray));
        return $resultArray;
    }

    /**
     * Let other plugins filter the members eligible for assignment.
     * Hook: $PLUGIN_HOOKS['roundrobin_filter_members'][<plugin>] = callable(array $params): array
     * $params = ['members' => rows from getGroupsUsersByCategory(), 'itilcategories_id' => int, 'groups_id' => int]
     *
     * @return array filtered member rows (same shape as getGroupsUsersByCategory)
     */
    public function applyMemberFilters(array $members, int $categoryId, int $groupId): array {
        global $PLUGIN_HOOKS;

        $params = ['members' => $members, 'itilcategories_id' => $categoryId, 'groups_id' => $groupId];
        if (!isset($PLUGIN_HOOKS['roundrobin_filter_members']) || !is_array($PLUGIN_HOOKS['roundrobin_filter_members'])) {
            return $members;
        }
        foreach ($PLUGIN_HOOKS['roundrobin_filter_members'] as $pluginKey => $callable) {
            if (!Plugin::isPluginActive($pluginKey)) {
                continue;
            }
            try {
                // The callback usually lives in the plugin's hook.php, which GLPI only includes on demand
                // (same as Plugin::doHookFunction()). Without this, CLI/cron ticket creation would skip the filter.
                Plugin::includeHook($pluginKey);
                if (!is_callable($callable)) {
                    PluginRoundRobinLogger::addWarning(__METHOD__ . ' - filter from plugin ' . $pluginKey . ' is not callable, ignored');
                    continue;
                }
                $result = call_user_func($callable, $params);
                if (is_array($result) && isset($result['members']) && is_array($result['members'])) {
                    $params['members'] = $result['members'];
                }
            } catch (\Throwable $e) {
                PluginRoundRobinLogger::addError(__METHOD__ . ' - filter from plugin ' . $pluginKey . ' failed: ' . $e->getMessage());
            }
        }
        PluginRoundRobinLogger::addDebug(__METHOD__ . ' - eligible members after filters: ' . count($params['members']) . '/' . count($members));
        return $params['members'];
    }

    /**
     * Find user to assign for a category - returns array with user_id and optionally group_id.
     * Members excluded by roundrobin_filter_members are skipped; null when nobody is eligible.
     * Returns data for the ticket `_actors` array
     * 
     * @param int $itilcategoriesId
     * @param bool $storeChoice Whether to update the last assignment index
     * @return array|null Array with 'user_id' and 'group_id' keys, or null if no assignment
     */
    public function findUserIdToAssign(int $itilcategoriesId, bool $storeChoice = true) {
        if (!$this->rrAssignmentsEntity->isCategoryActive($itilcategoriesId)) {
            PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - nothing to do (category disabled): ' . $itilcategoriesId);
            return null;
        }

        $groupIdForCategory = $this->rrAssignmentsEntity->getGroupByItilCategory($itilcategoriesId);
        if ($groupIdForCategory === null) {
            PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - no group assigned for category: ' . $itilcategoriesId);
            return null;
        }
        
        $categoryGroupMembers = $this->getGroupsUsersByCategory($itilcategoriesId);
        if (count($categoryGroupMembers) === 0) {
            /**
             * category w/o group, or group w/o users
             */
            PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - no group members found for category: ' . $itilcategoriesId);
            return null;
        }
        
        // Group-level rotation index (shared between categories that target the same group).
        // The index is kept over the FULL member list; members filtered out by other plugins
        // (hook roundrobin_filter_members) are skipped without shifting the turn of the others.
        $lastAssignmentIndex = $this->rrAssignmentsEntity->getLastGroupAssignmentIndex((int)$groupIdForCategory);
        $eligible    = $this->applyMemberFilters($categoryGroupMembers, $itilcategoriesId, (int)$groupIdForCategory);
        $eligibleIds = array_map(static fn(array $m): int => (int) $m['UserId'], $eligible);

        $last = $lastAssignmentIndex === null ? null : (int) $lastAssignmentIndex;
        $newAssignmentIndex = PluginRoundRobinRotation::pickNextIndex($last, $categoryGroupMembers, $eligibleIds);
        if ($newAssignmentIndex === null) {
            PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - no eligible member for category ' . $itilcategoriesId . ', ticket left unassigned');
            return null;
        }

        if ($storeChoice) {
            $this->rrAssignmentsEntity->updateLastGroupAssignmentIndex((int)$groupIdForCategory, (int)$newAssignmentIndex);
        }

        $userId = (int) $categoryGroupMembers[$newAssignmentIndex]['UserId'];

        $assignGroupId = null;
        if ($this->rrAssignmentsEntity->getOptionAutoAssignGroup() === 1) {
            $gid = $this->rrAssignmentsEntity->getGroupByItilCategory($itilcategoriesId);
            $assignGroupId = ($gid !== null && $gid > 0) ? $gid : null;
        }

        PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - assigned user_id: ' . $userId . ', group_id: ' . var_export($assignGroupId, true));

        return [
            'user_id'  => $userId,
            'group_id' => $assignGroupId,
        ];
    }

    protected function getLastAssignmentIndex(CommonDBTM $item) {
        $itilcategoriesId = $this->getTicketCategory($item);
        // Kept for backward compatibility, no longer used with group-level tracking.
        return null;
    }

    public function itemPurged(CommonDBTM $item) {
        PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - nothing to do');
    }

    public function itemDeleted(CommonDBTM $item) {
        PluginRoundRobinLogger::addDebug(__FUNCTION__ . ' - nothing to do');
    }

}
