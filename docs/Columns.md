# Import output column headers

Use **Import output column headers** in the profile editor to arrange a custom output layout from a destination's column list. The import sets output field names and order. The **Feed field mapping** section controls which Magento attributes supply the values.

1. Select the profile's destination channel and output format.
2. Open **Import output column headers** and choose the format of the header you want to paste. Choose CSV for commas or TSV for tabs, even if the profile exports XML or JSON. Choosing semicolon or pipe also sets that separator on CSV output. The fixed ChatGPT discovery schema does not allow custom headers.
3. Paste only the header row and select **Review columns**.
4. Check each suggested field. Choose a field manually for any unmatched column, or choose **Omit column**. Map each field at most once and include the selected channel's required fields.
5. Select **Apply to draft** to replace the output field list in the custom layout. Review the new layout with **Preview** and save the profile when ready.

For example, a CSV header can start with:

```csv
SKU,Product Title,Product URL,Price
```

These names can match the offer ID, title, product URL and price. Complete the header with the remaining fields required by your channel. The tool also recognizes aliases from the selected channel's preset. It preserves the case and order of included column names.

The same naming rules as the custom layout editor apply. Column names must be distinct and start with a letter or underscore. CSV, TSV, JSON and JSON Lines layouts accept embedded spaces. XML names require a single token and cannot start with `xml`. Edit the pasted header or omit any column with a name that the output format cannot use.

The import runs in the browser. A failed import leaves the current draft layout intact. Applying a valid import keeps existing valid XML root and item names and replaces the output field list. Save separately to create a new profile revision.
