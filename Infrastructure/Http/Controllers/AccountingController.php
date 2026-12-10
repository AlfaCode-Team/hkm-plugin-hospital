<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\AccountingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The chart of accounts, the journal, supplier bills and the bank. */
final class AccountingController
{
    public function __construct(
        private readonly AccountingServiceContract $accounting,
    ) {
    }

    public function accounts(Request $request): Response
    {
        return Response::json($this->accounting->accounts(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function createAccount(Request $request): Response
    {
        return Response::json($this->accounting->createAccount(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateAccount(Request $request, string $id): Response
    {
        return Response::json($this->accounting->updateAccount(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function seed(Request $request): Response
    {
        return Response::json($this->accounting->seedChartOfAccounts(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function journal(Request $request): Response
    {
        return Response::json($this->accounting->journal(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showEntry(Request $request, string $id): Response
    {
        return Response::json($this->accounting->showEntry(HospitalContext::fromRequest($request), $id));
    }

    public function postEntry(Request $request): Response
    {
        return Response::json($this->accounting->postEntry(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function ledger(Request $request, string $id): Response
    {
        return Response::json($this->accounting->ledger(HospitalContext::fromRequest($request), $id, $request->queryAll()));
    }

    public function trialBalance(Request $request): Response
    {
        return Response::json($this->accounting->trialBalance(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function vendorBills(Request $request): Response
    {
        return Response::json($this->accounting->vendorBills(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showVendorBill(Request $request, string $id): Response
    {
        return Response::json($this->accounting->showVendorBill(HospitalContext::fromRequest($request), $id));
    }

    public function recordVendorBill(Request $request): Response
    {
        return Response::json($this->accounting->recordVendorBill(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function payVendorBill(Request $request, string $id): Response
    {
        return Response::json($this->accounting->payVendorBill(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function cancelVendorBill(Request $request, string $id): Response
    {
        return Response::json($this->accounting->cancelVendorBill(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function bankTransactions(Request $request): Response
    {
        return Response::json($this->accounting->bankTransactions(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function recordBankTransaction(Request $request): Response
    {
        return Response::json($this->accounting->recordBankTransaction(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function transferBetweenAccounts(Request $request): Response
    {
        return Response::json($this->accounting->transferBetweenAccounts(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function reconcile(Request $request): Response
    {
        return Response::json($this->accounting->reconcile(HospitalContext::fromRequest($request), $request->all()));
    }

    public function reconciliation(Request $request, string $id): Response
    {
        return Response::json($this->accounting->reconciliation(HospitalContext::fromRequest($request), $id, $request->queryAll()));
    }
}
