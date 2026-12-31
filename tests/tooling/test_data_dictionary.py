import copy
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location("data_dictionary", str(ROOT / "tools/data_dictionary.py"))
dd = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(dd)


def col(name, ordinal, sql_type="bigint unsigned", key=""):
    return dict(name=name, ordinal=ordinal, type=sql_type, nullable=False,
                default_kind="null_or_unspecified", key=key, auto_increment=False,
                generated=False, on_update=False, character_set=None, collation=None)


def table(name, columns, indexes=None, fks=None):
    return dict(name=name, kind="BASE TABLE", engine="InnoDB", collation="utf8mb4_unicode_ci",
                columns=columns, indexes=indexes or [], foreign_keys=fks or [])


def sample():
    fk = dict(name="jobs_customer_id_foreign", target_table="users", external=False,
              update_rule="RESTRICT", delete_rule="CASCADE",
              columns=[dict(position=1, column="customer_id", target_column="id")])
    idx = dict(name="jobs_request_unique", unique=True, type="BTREE",
               columns=[dict(position=1, name="customer_id", prefix_length=None, sort_order="A"),
                        dict(position=2, name="id", prefix_length=None, sort_order="A")])
    return dict(format="trustfix-schema-v1",
                tables=[table("users", [col("id", 1, key="PRI"), col("password", 2, "varchar(255)")]),
                        table("jobs", [col("id", 1, key="PRI"), col("customer_id", 2),
                                       col("unknown_fixture", 3, "json")], [idx], [fk])])


class DictionaryTests(unittest.TestCase):
    def test_canonical_and_foreign_keys(self):
        before = sample()
        after = copy.deepcopy(before)
        after["tables"].reverse()
        after["tables"][0]["columns"].reverse()
        after["tables"][0]["indexes"][0]["columns"].reverse()
        self.assertEqual(dd.compare(before, after), [])
        catalog = dd.annotations(dd.GOV / "annotations.json")
        rows = dd.enrich(before, catalog)
        row = next(r for r in rows if r["column"] == "customer_id")
        self.assertEqual(row["references"], "users.id")
        self.assertEqual(row["annotation_status"], "proposed")

    def test_reject_unexpected_values_and_dangling_fk(self):
        for edit in (lambda s: s["tables"][0]["columns"][0].update(actual_value="SECRET_FIXTURE"),
                     lambda s: s["tables"][0]["columns"][0].update(type="enum('SECRET_FIXTURE')"),
                     lambda s: s["tables"][0]["columns"][0].update(default_kind="SECRET_FIXTURE"),
                     lambda s: s["tables"][1]["foreign_keys"][0].update(target_table="missing"),
                     lambda s: s["tables"][0]["columns"][0].update(nullable=1)):
            data = sample()
            edit(data)
            with self.assertRaises(ValueError):
                dd.validate_snapshot(data)

    def test_drift(self):
        before = sample()
        after = copy.deepcopy(before)
        after["tables"][0]["columns"][1]["type"] = "varchar(512)"
        after["tables"][1]["indexes"][0]["unique"] = False
        after["tables"][1]["columns"].append(col("new_field", 4, "varchar(100)"))
        diff = dd.compare(before, after)
        self.assertIn("CHANGED columns users.password (type)", diff)
        self.assertIn("CHANGED indexes jobs.jobs_request_unique (unique)", diff)
        self.assertIn("ADDED columns jobs.new_field", diff)
        changed = copy.deepcopy(before)
        changed["tables"][1]["foreign_keys"][0]["delete_rule"] = "RESTRICT"
        self.assertIn("CHANGED foreign_keys jobs.jobs_customer_id_foreign (delete_rule)", dd.compare(before, changed))

    def test_generate_and_strict_review(self):
        catalog = dd.annotations(dd.GOV / "annotations.json")
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp)
            out = path / "generated"
            snapshot = path / "schema.json"
            snapshot.write_text(dd.json_text(sample()))
            dd.generate(sample(), catalog, out)
            self.assertEqual({p.name for p in out.iterdir()},
                             {"schema_snapshot.json", "data_dictionary.json", "data_dictionary.csv",
                              "DATA_DICTIONARY.md", "ENTITY_RELATIONSHIPS.md", "review_queue.json"})
            review = json.loads((out / "review_queue.json").read_text())
            self.assertIn({"table": "jobs", "column": "unknown_fixture"}, review)
            self.assertEqual(dd.main(["validate", "--snapshot", str(snapshot)]), 0)
            self.assertEqual(dd.main(["validate", "--snapshot", str(snapshot), "--strict"]), 1)
            self.assertIn("customer_id", (out / "ENTITY_RELATIONSHIPS.md").read_text())
            with self.assertRaises(ValueError):
                dd.generate(sample(), catalog, out)
        self.assertEqual(dd.safe_cell("=1+1"), "'=1+1")
        self.assertEqual(dd.safe_cell("  @text"), "'  @text")

    def test_source_inventory_drift(self):
        with tempfile.TemporaryDirectory() as tmp:
            d = Path(tmp)
            f = d / "2026_01_01_fixture.php"
            f.write_text("<?php Schema::create('sample', function () {});")
            before = dd.source_inventory(d)
            ref = d / "ref.json"
            ref.write_text(dd.json_text(before))
            args = ["check-source", "--migrations", str(d), "--reference", str(ref)]
            self.assertEqual(dd.main(args), 0)
            f.write_text("<?php Schema::create('sample', function () {}); // edit")
            self.assertEqual(dd.main(args), 1)

    def test_full_repository_source_inventory(self):
        # Package overlay has no migrations; actual Git worktree/CI always has them.
        migrations = ROOT / "backend/database/migrations"
        if not migrations.is_dir():
            self.skipTest("Repository migration sources not included in overlay-only test")
        self.assertEqual(dd.main(["check-source", "--migrations", str(migrations)]), 0)

    def test_catalog_covers_source_tables(self):
        a = dd.annotations(dd.GOV / "annotations.json")
        inventory = dd.read_json(dd.GOV / "source_inventory.json")
        for entry in inventory["migrations"]:
            for t in entry["declared_tables"]:
                self.assertIn(t, a)
        self.assertEqual(a["calendar_connections"]["columns"]["refresh_token"]["classification"], "Restricted")
        self.assertEqual(a["users"]["columns"]["password"]["classification"], "Restricted")

if __name__ == "__main__":
    unittest.main()
