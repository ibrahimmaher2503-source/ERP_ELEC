<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE inventory_documents
    ADD COLUMN issue_purpose varchar(20) NOT NULL DEFAULT 'standard';

ALTER TABLE inventory_documents
    ADD CONSTRAINT inventory_document_issue_purpose
    CHECK (issue_purpose IN ('standard', 'replacement', 'rental') AND (kind = 'issue' OR issue_purpose = 'standard'));

CREATE OR REPLACE FUNCTION inventory_require_financial_commit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.operation='purchase_receipt' THEN
  IF NOT EXISTS(SELECT 1 FROM purchasing_receipt_postings p JOIN purchasing_receipts r ON r.id=p.receipt_id WHERE p.movement_id=NEW.id AND r.status='posted') THEN RAISE EXCEPTION 'Purchase stock must commit with its source/FIFO/GRNI'; END IF;
 ELSIF NEW.operation='financial_opening' THEN
  IF NOT EXISTS(SELECT 1 FROM accounting_opening_batches b JOIN accounting_opening_lines l ON l.batch_id=b.id JOIN accounting_activation a ON a.id=1 JOIN inventory_fifo_layers f ON f.movement_id=NEW.id WHERE b.id::text=NEW.source_id AND b.status='posted' AND a.activated_at IS NOT NULL AND l.kind='inventory' AND l.reference=NEW.source_line AND l.product_id=NEW.product_id AND l.warehouse_id=NEW.warehouse_id AND l.quantity=NEW.quantity AND f.original_value=l.amount) THEN RAISE EXCEPTION 'Opening stock must commit with approved company activation'; END IF;
 ELSIF NEW.operation IN ('issue_post','adjustment_post','replacement_issue','rental_issue') AND NEW.quantity<0 THEN
  IF NOT EXISTS(SELECT 1 FROM inventory_movement_journals v LEFT JOIN accounting_journals j ON j.id=v.journal_id WHERE v.movement_id=NEW.id AND v.amount=(SELECT coalesce(sum(amount),0) FROM inventory_fifo_allocations WHERE movement_id=NEW.id) AND ((v.amount=0 AND v.journal_id IS NULL) OR (v.amount>0 AND j.status='posted' AND j.source_key='inventory-movement:'||NEW.id AND v.amount=(SELECT sum(debit) FROM accounting_journal_lines WHERE journal_id=j.id)))) THEN RAISE EXCEPTION 'FIFO stock issue must commit with its matching journal'; END IF;
 END IF;
 RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION inventory_require_correction_commit() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE c inventory_fifo_corrections%ROWTYPE; o inventory_movements%ROWTYPE; a inventory_fifo_allocations%ROWTYPE; d inventory_documents%ROWTYPE; v numeric; q numeric;
BEGIN
 IF NEW.operation NOT IN ('correction','replacement_return','rental_return') THEN RETURN NEW; END IF;
 SELECT * INTO c FROM inventory_fifo_corrections WHERE movement_id=NEW.id;
 SELECT * INTO o FROM inventory_movements WHERE id=NEW.reversal_id;
 SELECT * INTO d FROM inventory_documents WHERE id=o.document_id;
 IF NEW.operation IN ('replacement_return','rental_return') THEN
  IF c.movement_id IS NULL OR o.id IS NULL OR c.original_movement_id<>o.id OR o.reversal_id IS NOT NULL OR d.status<>'posted' OR d.kind<>'issue'
  OR d.approved_by IS NULL OR (d.approved_by=d.created_by AND NOT org_allows_self_approval(d.approved_by,'inventory')) OR o.source_module<>'Inventory'
  OR (NEW.operation='replacement_return' AND o.operation<>'replacement_issue')
  OR (NEW.operation='rental_return' AND o.operation<>'rental_issue')
  OR NEW.source_module<>'Inventory' OR NEW.source_id<>o.id::text OR NEW.source_line<>o.id::text
  OR NEW.warehouse_id<>o.warehouse_id OR NEW.product_id<>o.product_id OR NEW.quantity<=0 OR o.quantity>=0
  OR abs(NEW.quantity)<>c.quantity THEN RAISE EXCEPTION 'Loan return requires matching approved replacement/rental issue and exact FIFO link'; END IF;
 ELSE
  IF c.movement_id IS NULL OR o.id IS NULL OR c.original_movement_id<>o.id OR o.reversal_id IS NOT NULL OR d.status<>'posted' OR d.kind NOT IN ('issue','adjustment')
  OR d.approved_by IS NULL OR (d.approved_by=d.created_by AND NOT org_allows_self_approval(d.approved_by,'inventory')) OR o.source_module<>'Inventory' OR o.operation NOT IN ('issue_post','adjustment_post','replacement_issue','rental_issue') OR NEW.source_module<>'Inventory'
  OR NEW.source_id<>o.id::text OR NEW.source_line<>o.id::text OR NEW.warehouse_id<>o.warehouse_id OR NEW.product_id<>o.product_id OR NEW.quantity*o.quantity>=0
  OR abs(NEW.quantity)<>c.quantity THEN RAISE EXCEPTION 'Correction requires original approved source and exact FIFO link'; END IF;
 END IF;
 IF (SELECT coalesce(sum(quantity),0) FROM inventory_fifo_corrections WHERE original_movement_id=o.id)>abs(o.quantity) THEN RAISE EXCEPTION 'Correction exceeds original quantity'; END IF;
 IF NEW.quantity>0 THEN
  SELECT * INTO a FROM inventory_fifo_allocations WHERE id=c.allocation_id;
  IF a.movement_id<>o.id OR a.layer_id<>c.source_layer_id OR (SELECT coalesce(sum(quantity),0) FROM inventory_fifo_corrections WHERE allocation_id=a.id)>a.quantity
  OR (SELECT coalesce(sum(amount),0) FROM inventory_fifo_corrections WHERE allocation_id=a.id)>a.amount
  OR NOT EXISTS(SELECT 1 FROM inventory_fifo_layers f JOIN inventory_fifo_layers s ON s.id=c.source_layer_id WHERE f.movement_id=NEW.id AND f.original_quantity=c.quantity AND f.original_value=c.amount AND f.received_on=s.received_on) THEN RAISE EXCEPTION 'Correction receipt must restore original FIFO cost/date'; END IF;
 ELSE
  IF NOT EXISTS(SELECT 1 FROM inventory_fifo_layers WHERE id=c.source_layer_id AND movement_id=o.id)
  OR EXISTS(SELECT 1 FROM inventory_fifo_allocations WHERE movement_id=NEW.id AND layer_id<>c.source_layer_id) THEN RAISE EXCEPTION 'Correction must consume its original receipt layer'; END IF;
  SELECT coalesce(sum(amount),0),coalesce(sum(quantity),0) INTO v,q FROM inventory_fifo_allocations WHERE movement_id=NEW.id;
  IF v<>c.amount OR q<>c.quantity THEN RAISE EXCEPTION 'Correction consumption mismatch'; END IF;
 END IF;
 IF NOT EXISTS(SELECT 1 FROM inventory_corrections WHERE correcting_movement_id=NEW.id AND movement_id=o.id AND status='posted' AND quantity=c.quantity)
 OR NOT EXISTS(SELECT 1 FROM inventory_movement_journals x LEFT JOIN accounting_journals j ON j.id=x.journal_id WHERE x.movement_id=NEW.id AND x.amount=c.amount
 AND ((c.amount=0 AND x.journal_id IS NULL) OR (c.amount>0 AND j.status='posted' AND j.source_key='inventory-movement:'||NEW.id AND c.amount=(SELECT sum(debit) FROM accounting_journal_lines WHERE journal_id=j.id) AND c.amount=(SELECT sum(credit) FROM accounting_journal_lines WHERE journal_id=j.id)))) THEN RAISE EXCEPTION 'Correction must commit with source evidence and balanced GL'; END IF;
 RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION inventory_require_fifo_cost_lineage() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE actual numeric; expected numeric;
BEGIN
 IF NEW.operation='transfer_receive' THEN
  SELECT f.unit_cost,s.unit_cost INTO actual,expected FROM inventory_fifo_layers f
  JOIN inventory_transfer_allocations a ON a.movement_id=f.movement_id JOIN inventory_transfer_lots t ON t.id=a.lot_id
  JOIN inventory_fifo_allocations x ON x.id=t.allocation_id JOIN inventory_fifo_layers s ON s.id=x.layer_id WHERE f.movement_id=NEW.id;
 ELSIF NEW.operation IN ('correction','replacement_return','rental_return') AND NEW.quantity>0 THEN
  SELECT f.unit_cost,s.unit_cost INTO actual,expected FROM inventory_fifo_layers f JOIN inventory_fifo_corrections c ON c.movement_id=f.movement_id
  JOIN inventory_fifo_layers s ON s.id=c.source_layer_id WHERE f.movement_id=NEW.id;
 ELSIF NEW.operation='adjustment_post' AND NEW.quantity>0 THEN
  SELECT f.unit_cost,l.unit_cost INTO actual,expected FROM inventory_fifo_layers f JOIN inventory_document_lines l ON l.id=NEW.source_line::bigint AND l.document_id=NEW.document_id WHERE f.movement_id=NEW.id;
 ELSE RETURN NEW;
 END IF;
 IF actual IS NULL OR expected IS NULL OR actual<>expected THEN RAISE EXCEPTION 'FIFO unit cost must retain its authorized source'; END IF;
 RETURN NEW;
END $$;
SQL);

        $definition = DB::selectOne("SELECT pg_get_functiondef('inventory_require_serial_fifo()'::regprocedure) AS body")->body;
        if (! str_contains($definition, "'replacement_return'")) {
            $needle = "'sales_return'";
            abort_unless(str_contains($definition, $needle), 500, 'Serial FIFO guard changed unexpectedly.');
            DB::unprepared(str_replace($needle, $needle.",'replacement_return','rental_return'", $definition));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Retain replacement/rental stock history: this migration cannot be rolled back.');
    }
};
