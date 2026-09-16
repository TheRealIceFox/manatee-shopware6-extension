<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use RuntimeException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Throwable;

class PaymentStateService
{
    public function __construct(
        private readonly StateMachineRegistry $stateMachineRegistry,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly ConfigService $configService,
        private readonly Logger $logger,
    ) {
    }

    public function markInProgress(string $transactionId, Context $context): void
    {
        if ($this->hasState($transactionId, [
            OrderTransactionStates::STATE_IN_PROGRESS,
            OrderTransactionStates::STATE_PAID,
            OrderTransactionStates::STATE_CANCELLED,
            OrderTransactionStates::STATE_FAILED,
        ], $context)) {
            return;
        }

        $this->transition($transactionId, StateMachineTransitionActions::ACTION_PROCESS, $context);
    }

    public function markPaid(string $transactionId, Context $context): void
    {
        if ($this->hasState($transactionId, [OrderTransactionStates::STATE_PAID], $context)) {
            return;
        }

        if ($this->hasState($transactionId, [OrderTransactionStates::STATE_CANCELLED, OrderTransactionStates::STATE_FAILED], $context)) {
            $this->logger->warning('Payment confirmed after transaction was cancelled or failed. Manual review required.', [
                'transaction_id' => $transactionId,
            ]);
            return;
        }

        $this->transition($transactionId, StateMachineTransitionActions::ACTION_PAID, $context);
    }

    public function markCancelled(string $transactionId, Context $context): void
    {
        if ($this->hasState($transactionId, [
            OrderTransactionStates::STATE_PAID,
            OrderTransactionStates::STATE_CANCELLED,
            OrderTransactionStates::STATE_FAILED,
        ], $context)) {
            return;
        }

        $this->transition($transactionId, StateMachineTransitionActions::ACTION_CANCEL, $context);
    }

    public function markFailed(string $transactionId, Context $context): void
    {
        if ($this->hasState($transactionId, [
            OrderTransactionStates::STATE_PAID,
            OrderTransactionStates::STATE_CANCELLED,
            OrderTransactionStates::STATE_FAILED,
        ], $context)) {
            return;
        }

        $this->transition($transactionId, StateMachineTransitionActions::ACTION_FAIL, $context);
    }

    public function applyManateeStatus(
        string $transactionId,
        string $manateeStatus,
        Context $context,
        ?string $salesChannelId = null,
        ?string $currentManateeStatus = null,
    ): bool
    {
        if (!$this->isStatusProgression($currentManateeStatus, $manateeStatus)) {
            return false;
        }

        if ($this->hasState($transactionId, [OrderTransactionStates::STATE_PAID], $context)) {
            return true;
        }

        if ($this->hasState($transactionId, [OrderTransactionStates::STATE_CANCELLED, OrderTransactionStates::STATE_FAILED], $context)) {
            if (in_array($manateeStatus, ['confirmed', 'paid'], true)) {
                $this->logger->warning('Payment confirmed after transaction was cancelled or failed. Manual review required.', [
                    'transaction_id' => $transactionId,
                ]);
            }

            return true;
        }

        $targetState = match ($manateeStatus) {
            'detected', 'seen_in_mempool', 'confirming' => $this->configService->getDetectedTransactionState($salesChannelId),
            'confirmed', 'paid' => $this->configService->getConfirmedTransactionState($salesChannelId),
            'expired', 'cancelled' => $this->configService->getExpiredTransactionState($salesChannelId),
            'failed' => $this->configService->getFailedTransactionState($salesChannelId),
            default => null,
        };

        if ($targetState === null) {
            return false;
        }

        $this->applyTargetState($transactionId, $targetState, $context);

        return true;
    }

    public function hasState(string $transactionId, array $states, Context $context): bool
    {
        $criteria = (new Criteria([$transactionId]))->addAssociation('stateMachineState');
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();
        if ($transaction === null || !method_exists($transaction, 'getStateMachineState')) {
            return false;
        }

        $state = $transaction->getStateMachineState();
        if ($state === null || !method_exists($state, 'getTechnicalName')) {
            return false;
        }

        return in_array($state->getTechnicalName(), $states, true);
    }

    private function transition(string $transactionId, string $action, Context $context): void
    {
        try {
            $this->stateMachineRegistry->transition(
                new Transition(
                    'order_transaction',
                    $transactionId,
                    $action,
                    'stateId',
                ),
                $context,
            );
        } catch (Throwable $exception) {
            $this->logger->error('Shopware transaction state transition failed.', [
                'transaction_id' => $transactionId,
                'action' => $action,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException(
                sprintf('Shopware transaction transition "%s" failed.', $action),
                0,
                $exception,
            );
        }
    }

    private function applyTargetState(string $transactionId, string $targetState, Context $context): void
    {
        if ($this->hasState($transactionId, [$targetState], $context)) {
            return;
        }

        match ($targetState) {
            'open' => null,
            'in_progress' => $this->markInProgress($transactionId, $context),
            'paid' => $this->markPaid($transactionId, $context),
            'cancelled' => $this->markCancelled($transactionId, $context),
            'failed' => $this->markFailed($transactionId, $context),
            default => $this->logger->warning('Configured transaction state is not directly transitionable.', [
                'transaction_id' => $transactionId,
                'target_state' => $targetState,
            ]),
        };
    }

    private function isStatusProgression(?string $currentStatus, string $nextStatus): bool
    {
        $nextGroup = $this->statusGroup($nextStatus);
        if ($nextGroup === null) {
            return false;
        }

        $currentStatus = trim((string) $currentStatus);
        $currentGroup = $this->statusGroup($currentStatus);
        if ($currentGroup === null) {
            return true;
        }

        if ($currentGroup === 'confirmed') {
            return $nextGroup === 'confirmed';
        }

        if ($currentGroup === 'terminal') {
            return $nextStatus === $currentStatus;
        }

        return $this->statusRank($nextGroup) >= $this->statusRank($currentGroup);
    }

    private function statusGroup(string $status): ?string
    {
        return match ($status) {
            'pending', 'created', 'waiting_for_payment' => 'pending',
            'detected', 'seen_in_mempool', 'confirming' => 'detected',
            'confirmed', 'paid' => 'confirmed',
            'expired', 'cancelled', 'failed' => 'terminal',
            default => null,
        };
    }

    private function statusRank(string $group): int
    {
        return match ($group) {
            'pending' => 0,
            'detected' => 1,
            default => 2,
        };
    }
}
