"""Convert a publication received on stdin and verify the Parquet file on FD 3."""

import hashlib
import json
import os
import sys

MAX_LINE_BYTES = 4 * 1024 * 1024
MAX_GROUP_BYTES = 16 * 1024 * 1024
MAX_GROUP_ROWS = 2048


class InvalidSnapshot(Exception):
    """The approved snapshot could not be read as expected."""


def object_from_pairs(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise InvalidSnapshot
        result[key] = value
    return result


def row_bytes(values):
    return json.dumps(values, ensure_ascii=True, separators=(",", ":")).encode("ascii") + b"\n"


def write_snapshot(writer, pa, schema, expected_count, expected_hash):
    fields = schema.names
    allowed = set(fields) | {"_entity_id"}
    source_hash = hashlib.sha256()
    data_hash = hashlib.sha256()
    columns = [[] for _ in fields]
    size = count = 0
    while line := sys.stdin.buffer.readline(MAX_LINE_BYTES + 1):
        if len(line) > MAX_LINE_BYTES or not line.endswith(b"\n"):
            raise InvalidSnapshot
        source_hash.update(line)
        try:
            row = json.loads(line.decode("utf-8"), object_pairs_hook=object_from_pairs)
        except (UnicodeDecodeError, json.JSONDecodeError, RecursionError) as error:
            raise InvalidSnapshot from error
        if (
            not isinstance(row, dict)
            or not row.get("id")
            or row.keys() - allowed
            or not all(isinstance(value, str) for value in row.values())
        ):
            raise InvalidSnapshot
        count += 1
        if count > expected_count:
            raise InvalidSnapshot
        values = [row.get(field) for field in fields]
        data_hash.update(row_bytes(values))
        if len(columns[0]) >= MAX_GROUP_ROWS or size + len(line) > MAX_GROUP_BYTES:
            writer.write_table(pa.Table.from_arrays(columns, schema=schema))
            columns = [[] for _ in fields]
            size = 0
        for column, value in zip(columns, values):
            column.append(value)
        size += len(line)
    if count != expected_count or source_hash.hexdigest() != expected_hash:
        raise InvalidSnapshot
    if columns[0]:
        writer.write_table(pa.Table.from_arrays(columns, schema=schema))
    return data_hash.digest()


def verify(parquet, schema, expected_count, expected_hash):
    if not parquet.schema_arrow.equals(schema, check_metadata=True):
        raise RuntimeError
    if parquet.metadata.num_rows != expected_count:
        raise RuntimeError
    data_hash = hashlib.sha256()
    count = 0
    for batch in parquet.iter_batches(batch_size=MAX_GROUP_ROWS):
        for row in batch.to_pylist():
            data_hash.update(row_bytes([row[field] for field in schema.names]))
            count += 1
    if count != expected_count or data_hash.digest() != expected_hash:
        raise RuntimeError
    return {"rows": count, "row_groups": parquet.metadata.num_row_groups}


def main():
    try:
        import pyarrow as pa
        import pyarrow.parquet as pq
    except (ImportError, OSError):
        return 3
    try:
        _, profile, run, count, offers_hash, columns = sys.argv
        fields = json.loads(columns)
        schema = pa.schema([(name, pa.string()) for name in fields], metadata={
            "kramkit.profile_id": profile,
            "kramkit.publication_id": run,
            "kramkit.offers_sha256": offers_hash,
        })
        with os.fdopen(3, "r+b") as output:
            with pq.ParquetWriter(output, schema, compression="snappy", version="1.0") as writer:
                content_hash = write_snapshot(writer, pa, schema, int(count), offers_hash)
            output.flush()
            output.seek(0)
            result = verify(pq.ParquetFile(output), schema, int(count), content_hash)
        print(json.dumps(result, separators=(",", ":")))
        return 0
    except InvalidSnapshot:
        return 4
    except (OSError, TypeError, ValueError, RuntimeError):
        return 5


if __name__ == "__main__":
    sys.exit(main())
