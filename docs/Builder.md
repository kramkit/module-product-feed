# Visual feed builder

Open **Catalog → Inventory → Product Feeds and Catalog Audit** in Magento Admin and select a profile. Enter a profile name and choose the store view and channel before previewing changes.

## Map Magento sources

In **Feed field mapping**, drag a Magento attribute onto a feed field. For keyboard or touch, choose the destination in **Add to feed field** and activate an attribute. **Source applies to** switches between the product and its configurable parent. The builder uses the first populated source. Use the arrow controls to change priority and **Fixed fallback** for a default when all attribute sources are empty. **Show empty advanced fields** exposes optional fields used by channel and custom layouts.

Use **Suggest mappings** to find likely matches by Magento attribute code and label. Preview a configurable child SKU first to include missing variant options in those suggestions. Review and apply a suggestion individually. A variant suggestion puts the variant source first and keeps the existing sources as fallbacks.

## Map categories

Open **Category taxonomy** to browse and search the selected store view's category tree. Add a category and enter the official channel taxonomy ID or path. Use **Earlier** and **Later** to set priority when several categories match. A child offer can match its own assignments and its configurable parent's assignments. Matches use the category IDs assigned to those products. Mapping a branch category does not implicitly map every descendant.

## Filter and transform offers

Use **Offer filters** to include products that match all conditions or any condition. Nest groups to express mixed logic. For example, match **all** of `Availability equals in_stock` and a group that matches **any** of `Brand equals Étoile` or `SKU starts with OUTLET-`.

Sources include the mapped feed fields, product information and Magento attributes on the product or parent. Text comparisons match case exactly. Numeric comparisons accept a decimal point and compare the numeric amount of a mapped price or effective price. An empty condition group at the top of **Offer filters** applies no additional filter. The profile's main product and inventory filters still apply.

Use **Feed transformations** to trim, change case, set a value, concatenate values, calculate a custom label, or choose a value with an if/then condition. Transformations apply in order and can refer to the output of earlier steps. For instance, set **Custom label 0** to **Effective price × 1.25** with two decimal places, then use an if/then transformation to set **Custom label 1** when **Custom label 0** is at least `100`.

Concatenation joins the non-empty parts using the selected separator. Arithmetic supports addition, subtraction, multiplication and division, with zero to six decimal places. Missing or nonnumeric product values, an out-of-range result, or a product value of zero in the divisor leave the previous field value in place. An if/then transformation with no **Otherwise** value keeps the previous field value when its condition fails. Rules are limited to four levels of groups, 64 combined conditions and nested groups, 24 transformations, and eight parts per concatenation.

**Value replacements** applies exact replacements before offer filters and transformations. Channel validation checks the resulting offer values.

## Preview and save

Select **Preview** to inspect the unsaved configuration. Enter an exact SKU for a focused preview or leave it blank for a sample of up to 50 products. Review the counts, issues and sample offer fields. Run a full audit for catalog-wide checks after saving. Saving the profile stores the mapping, taxonomy and rules for later audits and feed generation.

## Integration and verification

Magento initializes the editor with `data-mage-init`. The dashboard layout renders `KramKit_ProductFeed::builder.phtml` through its `builder` child and loads `KramKit_ProductFeed::css/builder.css`. The form retains `definition[mapping]`, `definition[category_map]` and `definition[value_map]`. The visual rule state is stored in `definition[rules]`, with an empty string representing a profile with no visual rules. The editor posts the profile form and its form key to the Admin preview action. It also posts the chosen store view ID to that action to load the category tree on demand.

Run `node --test Test/Frontend/builder.test.cjs` from the module directory. Run `Test/Unit/Builder` under PHPUnit with Magento's vendor autoloader, phrase helper and module classes available.

In a Magento Admin test profile, choose a store with a configurable child that has an unmapped color attribute. Verify that the suggestion clears the variant warning on the next preview. Reorder sources with the keyboard, map a category, add a nested filter and set an arithmetic label. Preview the child SKU and check its eligibility, mapped taxonomy and label. Save, reopen the profile and preview it again. Confirm an audit of the saved profile uses the same values.
