<template>
  <div class="page">
    <PageHeader
      :title="isEdit ? $t('UpdateProduct') : $t('AddProduct')"
      :breadcrumb="[$t('Products'), isEdit ? $t('UpdateProduct') : $t('AddProduct')]"
    >
      <template #extra>
        <a-space wrap>
          <a-button :aria-expanded="advanced" @click="advanced = !advanced">{{ advanced ? labels.hideAdvanced : labels.advanced }}</a-button>
          <a-button @click="$router.push('/products')">{{ $t('Cancel') }}</a-button>
          <a-button type="primary" :loading="submitting" @click="submit">{{ $t('submit') }}</a-button>
        </a-space>
      </template>
    </PageHeader>

    <div v-if="loadingRecord" style="display: flex; justify-content: center; padding: 96px 0">
      <a-spin size="large" />
    </div>

    <a-form v-else ref="formRef" :model="product" :rules="rules" layout="vertical">
      <a-row :gutter="[16, 16]">
        <!-- ================= LEFT COLUMN ================= -->
        <a-col :xs="24" :xl="16">
          <!-- Basic information -->
          <a-card size="small" :title="$t('BasicInformation')" style="margin-bottom: 16px">
            <a-row :gutter="16">
              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('type')" name="type">
                  <a-select
                    v-model:value="product.type" :disabled="isEdit"
                    :options="[
                      { value: 'is_single', label: $t('StandardProduct') },
                      { value: 'is_variant', label: $t('VariableProduct') },
                      { value: 'is_service', label: $t('ServiceProduct') },
                      { value: 'is_combo', label: $t('ComboProduct') },
                    ]"
                    @change="onTypeChange"
                  />
                </a-form-item>
              </a-col>
              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('Name_product')" name="name">
                  <a-input v-model:value="product.name" />
                </a-form-item>
              </a-col>

              <a-col :xs="24" :md="12">
                <a-form-item
                  :label="$t('CodeProduct')" name="code"
                  :validate-status="codeExists ? 'error' : ''" :help="codeExists || undefined"
                >
                  <div style="display: flex; gap: 8px">
                    <a-input v-model:value="product.code" style="flex: 1" @change="codeExists = ''">
                      <template #addonAfter>
                        <a @click="generateCode">{{ $t('Generate') }}</a>
                      </template>
                    </a-input>
                    <ProductScanModal @scan="onCodeScan" />
                  </div>
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="24" :md="12">
                <a-form-item :label="$t('BarcodeSymbology')" name="Type_barcode">
                  <a-select
                    v-model:value="product.Type_barcode"
                    :options="['CODE128', 'CODE39', 'EAN13', 'EAN8', 'UPC'].map(v => ({ value: v, label: v }))"
                    @change="onSymbologyChange"
                  />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced && showGtin" :xs="24" :md="8">
                <a-form-item :label="$t('Barcode_GTIN')">
                  <a-input v-model:value="product.gtin" />
                </a-form-item>
              </a-col>

              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('Categorie')" name="assigned_category_ids">
                  <a-select
                    v-model:value="product.assigned_category_ids" mode="multiple"
                    show-search option-filter-prop="label" :placeholder="$t('Choose_Category')"
                    :options="categoryOptions" @change="onCategoriesChange"
                  />
                  <a class="quick-add" @click="openQuickCategory">+ {{ $t('Add') }} {{ $t('Categorie') }}</a>
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="24" :md="12">
                <a-form-item :label="$t('SubCategory')">
                  <a-select
                    v-model:value="product.assigned_subcategory_ids" mode="multiple" allow-clear
                    show-search option-filter-prop="label" :placeholder="$t('Choose_Sub_Category')"
                    :options="subcategoryOptions"
                  />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="24" :md="12">
                <a-form-item :label="$t('Brand')">
                  <a-select
                    v-model:value="product.brand_id" allow-clear show-search option-filter-prop="label"
                    :placeholder="$t('Choose_Brand')" :options="brandOptions"
                  />
                  <a class="quick-add" @click="openQuickBrand">+ {{ $t('Add') }} {{ $t('Brand') }}</a>
                </a-form-item>
              </a-col>
              <!-- Specs («المواصفات»): one value per attribute for the whole product -->
              <a-col :span="24">
                <a-form-item :label="labels.specs" :extra="labels.specsHelp" class="specs-item">
                  <div v-for="(row, i) in specs" :key="row.key" class="spec-row">
                    <a-select
                      v-model:value="row.attribute_id" show-search option-filter-prop="label" class="spec-attr"
                      :options="specAttrOptions(row)" :placeholder="labels.specAttribute" :aria-label="labels.specAttribute"
                    />
                    <a-auto-complete
                      v-model:value="row.value" class="spec-value" :options="specValueOptions(row)" :filter-option="filterValue"
                      :default-active-first-option="false" :placeholder="labels.specValue" :aria-label="labels.specValue" :maxlength="100"
                    />
                    <a-button type="text" danger :aria-label="$t('Del')" @click="specs.splice(i, 1)"><DeleteOutlined /></a-button>
                  </div>
                  <div class="spec-actions">
                    <a-button size="small" @click="addSpec()"><template #icon><PlusOutlined /></template>{{ labels.addSpec }}</a-button>
                    <a-button v-if="canManageAttributes" size="small" type="link" @click="openNewAttribute('spec')">{{ labels.newAttribute }}</a-button>
                  </div>
                </a-form-item>
              </a-col>
              <a-col v-if="addons.clothing || product.size_guide_id" :xs="24" :md="12">
                <a-form-item :label="$t('Size_Guide')" :extra="labels.guideHelp">
                  <a-select
                    v-model:value="product.size_guide_id" allow-clear show-search option-filter-prop="label"
                    :options="sizeGuides.map(s => ({ value: s.id, label: s.name }))" :placeholder="categoryGuide || labels.categoryDefault"
                  />
                </a-form-item>
              </a-col>
            </a-row>
          </a-card>

          <!-- Pricing -->
          <a-card v-if="product.type !== 'is_variant' || advanced" size="small" :title="$t('Price')" style="margin-bottom: 16px">
            <a-row :gutter="16">
              <a-col v-if="product.type !== 'is_variant'" :xs="12" :md="6">
                <a-form-item :label="$t('Cost')" name="cost">
                  <a-input-number v-model:value="product.cost" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="product.type !== 'is_variant'" :xs="12" :md="6">
                <a-form-item :label="$t('Price')" name="price">
                  <a-input-number v-model:value="product.price" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced && hasTieredPricing" :xs="12" :md="6">
                <a-form-item :label="$t('Wholesale_Price')">
                  <a-input-number v-model:value="product.wholesale_price" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced && hasTieredPricing" :xs="12" :md="6">
                <a-form-item :label="$t('Min_Selling_Price')">
                  <a-input-number v-model:value="product.min_price" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="12" :md="6">
                <a-form-item :label="$t('OrderTax')">
                  <a-input-number v-model:value="product.TaxNet" :min="0" :max="100" addon-after="%" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="12" :md="6">
                <a-form-item :label="$t('TaxMethod')" name="tax_method">
                  <a-select
                    v-model:value="product.tax_method"
                    :options="[{ value: '1', label: 'Exclusive' }, { value: '2', label: 'Inclusive' }]"
                  />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="12" :md="6">
                <a-form-item :label="$t('Discount')">
                  <a-input-number v-model:value="product.discount" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="12" :md="6">
                <a-form-item :label="$t('Discount_Method')" name="discount_method">
                  <a-select
                    v-model:value="product.discount_method"
                    :options="[{ value: '1', label: $t('Fixed') }, { value: '2', label: $t('Percentage') }]"
                  />
                </a-form-item>
              </a-col>
            </a-row>
          </a-card>

          <!-- Variants: the product varies by up to three of the shop's own
               attributes (اللون، المقاس، السعة، النكهة…). -->
          <a-card v-if="product.type === 'is_variant'" size="small" :title="labels.variants" style="margin-bottom: 16px">
            <div class="axes-row">
              <a-form-item :label="labels.axes" :extra="labels.axesHelp" class="axes-pick">
                <a-select
                  v-model:value="axes" mode="multiple" :max-tag-count="3" :options="axisOptions"
                  :placeholder="labels.axesPlaceholder" option-filter-prop="label" @change="onAxesChange"
                />
              </a-form-item>
              <a-space wrap class="axes-actions">
                <a-button v-if="canManageAttributes" @click="openNewAttribute">
                  <template #icon><PlusOutlined /></template>{{ labels.newAttribute }}
                </a-button>
                <router-link to="/product-attributes" target="_blank">{{ labels.manageAttributes }}</router-link>
              </a-space>
            </div>

            <!-- One variant at a time -->
            <a-space v-if="axisAttrs.length" wrap class="variant-quick" style="margin-bottom: 12px">
              <a-auto-complete
                v-for="a in axisAttrs" :key="'quick-' + a.id" v-model:value="quick[a.id]" :options="valueOptions(a)"
                :placeholder="attrLabel(a)" :aria-label="attrLabel(a)" style="width: 150px" :filter-option="filterValue"
                :default-active-first-option="false" @keydown.enter.prevent="addVariantSoon"
              />
              <a-button type="primary" @click="addVariant">
                <template #icon><PlusOutlined /></template>{{ labels.addVariant }}
              </a-button>
              <a-button :type="gridOpen ? 'primary' : 'default'" @click="toggleGrid">
                <template #icon><AppstoreAddOutlined /></template>{{ $t('Generate_Combinations') }}
              </a-button>
            </a-space>
            <a-space v-else wrap style="margin-bottom: 12px">
              <a-input v-model:value="variantTag" :placeholder="labels.legacyVariant" @press-enter="addVariant" />
              <a-button type="primary" @click="addVariant">
                <template #icon><PlusOutlined /></template>{{ labels.addVariant }}
              </a-button>
            </a-space>

            <!-- Every missing combination of the chosen values, in one click -->
            <div v-if="gridOpen && axisAttrs.length" class="variant-grid">
              <p class="variant-grid-hint">{{ labels.gridHint }}</p>
              <a-row :gutter="12">
                <a-col v-for="a in axisAttrs" :key="'grid-' + a.id" :xs="24" :md="24 / Math.min(axisAttrs.length, 3)">
                  <a-form-item :label="attrLabel(a)">
                    <a-select
                      v-model:value="gridValues[a.id]" mode="tags" :token-separators="[',', '،']"
                      :options="valueOptions(a)" :placeholder="labels.gridValuesPlaceholder"
                    />
                    <div v-if="a.code === 'size' && addons.clothing" class="variant-grid-presets">
                      <span>{{ $t('Common_Sizes') }}:</span>
                      <a-button
                        v-for="preset in SIZE_PRESETS" :key="preset.join()" size="small" type="link"
                        @click="addPreset(a.id, preset)"
                      >
                        {{ preset[0] }} – {{ preset[preset.length - 1] }}
                      </a-button>
                    </div>
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('Default_Cost')">
                    <a-input-number v-model:value="gridCost" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('Default_Price')">
                    <a-input-number v-model:value="gridPrice" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
              </a-row>

              <div v-if="gridCombos.length" class="variant-grid-list">
                <span
                  v-for="combo in gridCombos.slice(0, 60)" :key="combo.key"
                  :class="['variant-grid-chip', combo.exists ? 'is-existing' : 'is-new']"
                >{{ combo.values.join(' / ') }}</span>
                <span v-if="gridCombos.length > 60" class="variant-grid-more">+{{ gridCombos.length - 60 }}</span>
              </div>

              <a-space wrap style="margin-top: 12px">
                <a-button type="primary" :disabled="!newCombinations.length" @click="generateCombinations">
                  {{ $t('Add_N_Combinations', { n: newCombinations.length }) }}
                </a-button>
                <a-button @click="gridOpen = false">{{ $t('Close') }}</a-button>
              </a-space>
            </div>
            <a-table
              :columns="variantColumns" :data-source="variants" :pagination="false"
              size="small" :row-key="r => r.var_id" :scroll="{ x: 'max-content' }"
              :locale="{ emptyText: $t('NodataAvailable') }"
            >
              <template #bodyCell="{ column, record, index }">
                <template v-if="column.key === 'image'">
                  <a-upload
                    :file-list="[]" :before-upload="f => { pickVariantImage(record, f); return false; }"
                    accept="image/*" :max-count="1"
                  >
                    <img
                      v-if="record.imagePreview || (record.image && record.image !== 'no-image.png')"
                      :src="record.imagePreview || `/images/products/${record.image}`"
                      class="variant-thumb"
                    />
                    <a-button v-else size="small"><UploadOutlined /></a-button>
                  </a-upload>
                </template>
                <template v-else-if="column.key === 'code'">
                  <div style="display: flex; gap: 4px; align-items: center">
                    <a-input v-model:value="record.code" size="small" style="flex: 1" />
                    <a-button size="small" type="text" @click="generateVariantCode(record)">
                      <template #icon><ReloadOutlined /></template>
                    </a-button>
                  </div>
                </template>
                <template v-else-if="column.key === 'gtin'"><a-input v-model:value="record.gtin" size="small" /></template>
                <template v-else-if="String(column.key).startsWith('axis-')">
                  <div class="axis-cell">
                    <span
                      v-if="column.attr.type === 'color'" class="axis-dot"
                      :style="{ background: hexFor(column.attr, record.options?.[column.attr.id]) || 'transparent' }"
                    />
                    <a-auto-complete
                      :value="record.options?.[column.attr.id]" :options="valueOptions(column.attr)" size="small"
                      :status="record.options?.[column.attr.id]?.trim() ? '' : 'error'" :aria-label="attrLabel(column.attr)"
                      :filter-option="filterValue" :default-active-first-option="false" style="width: 100%"
                      @change="value => setOption(record, column.attr.id, value)"
                    />
                  </div>
                </template>
                <template v-else-if="column.key === 'text'">
                  <a-input v-model:value="record.text" size="small" />
                </template>
                <template v-else-if="column.key === 'cost'"><a-input v-model:value="record.cost" size="small" /></template>
                <template v-else-if="column.key === 'price'"><a-input v-model:value="record.price" size="small" /></template>
                <template v-else-if="column.key === 'wholesale'"><a-input v-model:value="record.wholesale" size="small" /></template>
                <template v-else-if="column.key === 'min_price'"><a-input v-model:value="record.min_price" size="small" /></template>
                <template v-else-if="column.key === 'action'">
                  <a-button size="small" danger @click="variants.splice(index, 1)">
                    <template #icon><DeleteOutlined /></template>
                  </a-button>
                </template>
              </template>
            </a-table>
          </a-card>

          <!-- Combo ingredients -->
          <a-card v-if="product.type === 'is_combo'" size="small" :title="$t('Products')" style="margin-bottom: 16px">
            <a-select
              :value="null" show-search :filter-option="false" :placeholder="$t('Search_product')"
              style="width: 100%; margin-bottom: 12px"
              :options="comboOptions" @search="onComboSearch" @select="addMateriel"
            />
            <a-table
              :columns="materielColumns" :data-source="materiels" :pagination="false"
              size="small" :row-key="r => r.product_id" :scroll="{ x: 'max-content' }"
              :locale="{ emptyText: $t('NodataAvailable') }"
            >
              <template #bodyCell="{ column, record, index }">
                <template v-if="column.key === 'quantity'">
                  <a-input-number v-model:value="record.quantity" :min="1" size="small" style="width: 100%" />
                </template>
                <template v-else-if="column.key === 'total'">
                  {{ (Number(record.cost || 0) * Number(record.quantity || 0)).toFixed(2) }}
                </template>
                <template v-else-if="column.key === 'action'">
                  <a-button size="small" danger @click="materiels.splice(index, 1)">
                    <template #icon><DeleteOutlined /></template>
                  </a-button>
                </template>
              </template>
              <template #footer>
                <div style="text-align: right">
                  <strong>{{ $t('Total') }}: {{ comboTotalCost.toFixed(2) }}</strong>
                </div>
              </template>
            </a-table>
          </a-card>

          <!-- Units -->
          <a-card v-if="product.type === 'is_single' || product.type === 'is_variant'" size="small" :title="$t('Unit')" style="margin-bottom: 16px">
            <a-row :gutter="16">
              <a-col :xs="24" :md="8">
                <a-form-item :label="$t('BaseUnit')" name="unit_id">
                  <a-select
                    v-model:value="product.unit_id" show-search option-filter-prop="label"
                    :placeholder="$t('Choose_Base_Unit')" :options="unitOptions" @change="onBaseUnitChange"
                  />
                  <a class="quick-add" @click="openQuickUnit">+ {{ $t('Add') }} {{ $t('Unit') }}</a>
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="24" :md="8">
                <a-form-item :label="$t('UnitSale')">
                  <a-select
                    v-model:value="product.unit_sale_id" allow-clear
                    :placeholder="$t('Choose_Unit_Sale')" :options="subUnitOptions"
                  />
                </a-form-item>
              </a-col>
              <a-col v-if="advanced" :xs="24" :md="8">
                <a-form-item :label="$t('UnitPurchase')">
                  <a-select
                    v-model:value="product.unit_purchase_id" allow-clear
                    :placeholder="$t('Choose_Unit_Purchase')" :options="subUnitOptions"
                  />
                </a-form-item>
              </a-col>
            </a-row>
          </a-card>

          <!-- Inventory / dimensions -->
          <a-card v-if="advanced" size="small" :title="$t('Details')" style="margin-bottom: 16px">
            <a-row :gutter="16">
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('StockAlert')">
                  <a-input-number v-model:value="product.stock_alert" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Points')">
                  <a-input-number v-model:value="product.points" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Weight')">
                  <a-input-number v-model:value="product.weight" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col v-if="product.is_batch_tracked" :xs="12" :md="8">
                <a-form-item :label="$t('Shelf_Life_Days')">
                  <a-input-number v-model:value="product.shelf_life_days" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Length')">
                  <a-input-number v-model:value="product.length" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Width')">
                  <a-input-number v-model:value="product.width" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Height')">
                  <a-input-number v-model:value="product.height" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
            </a-row>
          </a-card>

          <!-- Multi-pack selling (single products: one flat list; variant
               products: one pack list per variant) -->
          <!-- Price levels: each level's own price for this item (empty = the level's formula). -->
          <a-card
            v-if="advanced && priceTiers.length && (product.type === 'is_single' || (product.type === 'is_variant' && variants.length))"
            size="small" :title="labels.tierPrices" style="margin-bottom: 16px" data-testid="tier-prices"
          >
            <p class="packs-help">{{ labels.tierPricesHelp }}</p>
            <a-row v-if="product.type === 'is_single'" :gutter="16">
              <a-col v-for="t in priceTiers" :key="t.id" :xs="12" :md="6">
                <a-form-item :label="t.name">
                  <a-input-number
                    :value="tierPrices[t.id]" :min="0" style="width: 100%"
                    :placeholder="tierPlaceholder(t, product.price, product.wholesale_price, product.min_price)"
                    :aria-label="t.name"
                    @update:value="val => setTierPrice(tierPrices, t.id, val)"
                  />
                </a-form-item>
              </a-col>
            </a-row>
            <a-table
              v-else
              :columns="tierColumns" :data-source="variants" :pagination="false" size="small"
              :row-key="(v, i) => v.id || `n-${i}`" :scroll="{ x: 'max-content' }"
            >
              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'variant'">{{ record.text || record.name }}</template>
                <template v-else-if="column.tierId">
                  <a-input-number
                    :value="(record.tier_prices || {})[column.tierId]" :min="0" style="width: 120px"
                    :placeholder="tierPlaceholder(column.tier, record.price, record.wholesale, record.min_price || product.min_price)"
                    :aria-label="`${column.title} — ${record.text || record.name}`"
                    @update:value="val => setTierPrice(record.tier_prices || (record.tier_prices = {}), column.tierId, val)"
                  />
                </template>
              </template>
            </a-table>
          </a-card>

          <a-card
            v-if="advanced && enableMultiPack && (product.type === 'is_single' || (product.type === 'is_variant' && variants.length))"
            size="small" :title="$t('Multi_Pack_Selling')" style="margin-bottom: 16px"
          >
            <template #extra>
              <a-button v-if="product.type === 'is_single'" size="small" @click="addPack">
                <template #icon><PlusOutlined /></template>
                {{ $t('Add') }}
              </a-button>
            </template>
            <p class="packs-help">{{ labels.packsHelp }}</p>
            <a-table
              v-if="product.type === 'is_single'"
              :columns="packColumns" :data-source="packs" :pagination="false"
              size="small" :row-key="(_r, i) => i" :scroll="{ x: 'max-content' }"
            >
              <template #bodyCell="{ column, record, index }">
                <template v-if="column.key === 'name'">
                  <a-input v-model:value="record.name" size="small" :disabled="record.is_default" />
                </template>
                <template v-else-if="column.key === 'barcode'">
                  <span v-if="record.is_default" class="pack-own-code">{{ labels.packBarcodeOwn }}</span>
                  <a-input v-else v-model:value="record.barcode" size="small" :maxlength="191" :placeholder="labels.packBarcodePlaceholder" :aria-label="labels.packBarcode" />
                </template>
                <template v-else-if="column.key === 'multiplier'">
                  <a-input-number v-model:value="record.multiplier" :min="1" size="small" :disabled="record.is_default" style="width: 100%" />
                </template>
                <template v-else-if="column.key === 'price'">
                  <a-input-number v-model:value="record.price" :min="0" size="small" style="width: 100%" />
                </template>
                <template v-else-if="column.key === 'is_active'">
                  <a-switch v-model:checked="record.is_active" size="small" :disabled="record.is_default" />
                </template>
                <template v-else-if="column.key === 'action'">
                  <a-button v-if="!record.is_default" size="small" danger @click="packs.splice(index, 1)">
                    <template #icon><DeleteOutlined /></template>
                  </a-button>
                  <a-tag v-else>{{ $t('Default') }}</a-tag>
                </template>
              </template>
            </a-table>
            <template v-else>
              <div v-for="v in variants" :key="v.var_id" class="variant-pack-block">
                <div class="variant-pack-head">
                  <strong>{{ v.text }}</strong>
                  <a-button size="small" @click="addVariantPack(v)">
                    <template #icon><PlusOutlined /></template>
                    {{ $t('Add') }}
                  </a-button>
                </div>
                <a-table
                  :columns="packColumns" :data-source="v.packs || []" :pagination="false"
                  size="small" :row-key="(_r, i) => i" :scroll="{ x: 'max-content' }"
                >
                  <template #bodyCell="{ column, record, index }">
                    <template v-if="column.key === 'name'">
                      <a-input v-model:value="record.name" size="small" :disabled="record.is_default" />
                    </template>
                    <template v-else-if="column.key === 'barcode'">
                      <span v-if="record.is_default" class="pack-own-code">{{ labels.packBarcodeOwn }}</span>
                      <a-input v-else v-model:value="record.barcode" size="small" :maxlength="191" :placeholder="labels.packBarcodePlaceholder" :aria-label="labels.packBarcode" />
                    </template>
                    <template v-else-if="column.key === 'multiplier'">
                      <a-input-number v-model:value="record.multiplier" :min="1" size="small" :disabled="record.is_default" style="width: 100%" />
                    </template>
                    <template v-else-if="column.key === 'price'">
                      <a-input-number v-model:value="record.price" :min="0" size="small" style="width: 100%" />
                    </template>
                    <template v-else-if="column.key === 'is_active'">
                      <a-switch v-model:checked="record.is_active" size="small" :disabled="record.is_default" />
                    </template>
                    <template v-else-if="column.key === 'action'">
                      <a-button v-if="!record.is_default" size="small" danger @click="v.packs.splice(index, 1)">
                        <template #icon><DeleteOutlined /></template>
                      </a-button>
                      <a-tag v-else>{{ $t('Default') }}</a-tag>
                    </template>
                  </template>
                </a-table>
              </div>
            </template>
          </a-card>

          <!-- Opening stock -->
          <details
            v-if="(product.type === 'is_single' || (!isEdit && product.type === 'is_variant' && variants.length)) && warehouses.length"
            class="opening-stock"
          >
            <summary>{{ $t('OpeningStock') }}</summary>
            <a-card size="small">
              <div class="wh-grid">
              <div v-for="w in warehouses" :key="w.id" class="wh-tile">
                <div class="wh-head">
                  <span class="wh-icon"><ShopOutlined /></span>
                  <span class="wh-name" :title="w.name">{{ w.name }}</span>
                </div>
                <!-- Variant products (create only): one opening quantity per variant. -->
                <div v-if="product.type === 'is_variant'" class="wh-variants">
                  <div v-for="v in variants" :key="v.var_id" class="wh-variant-row">
                    <span class="wh-variant-name" :title="v.text">{{ v.text }}</span>
                    <a-input-number
                      :value="v.opening?.[w.id]" :min="0" :placeholder="$t('Quantity')" class="wh-qty"
                      @update:value="val => setVariantOpening(v, w.id, val)"
                    />
                  </div>
                </div>
                <div v-else class="wh-fields">
                  <a-input-number
                    v-if="!isEdit" v-model:value="warehouseRows[w.id].qte"
                    :min="0" :placeholder="$t('Quantity')" class="wh-qty"
                  />
                  <!-- Location assignment is an EDIT-only concern: on create the
                       tile shows just the warehouse + opening quantity. -->
                  <template v-if="isEdit">
                    <a-select
                      v-model:value="warehouseRows[w.id].warehouse_location_id"
                      allow-clear :placeholder="$t('Location')" class="wh-loc"
                      :options="(locationsByWarehouse[w.id] || []).map(l => ({ value: l.id, label: l.label }))"
                    />
                    <a-tooltip :title="$t('Add')">
                      <a-button @click="openQuickLocation(w.id)">
                        <template #icon><PlusOutlined /></template>
                      </a-button>
                    </a-tooltip>
                  </template>
                </div>
              </div>
              </div>
            </a-card>
          </details>

          <!-- Storefront: tags / FAQs -->
          <a-card v-if="advanced" size="small" :title="$t('Store')" style="margin-bottom: 16px">
            <a-form-item :label="$t('Tags')">
              <a-select v-model:value="tags" mode="tags" :token-separators="[',']" :placeholder="$t('Tags')" />
            </a-form-item>
            <a-form-item :label="'FAQ'" style="margin-bottom: 0">
              <div v-for="(f, i) in faqs" :key="'faq' + i" class="faq-row">
                <a-input v-model:value="f.question" :placeholder="$t('Question')" style="flex: 1" />
                <a-input v-model:value="f.answer" :placeholder="$t('Answer')" style="flex: 2" />
                <a-button danger @click="faqs.splice(i, 1)">
                  <template #icon><DeleteOutlined /></template>
                </a-button>
              </div>
              <a-button size="small" style="margin-top: 8px" @click="faqs.push({ question: '', answer: '' })">
                <template #icon><PlusOutlined /></template>
                {{ $t('Add') }}
              </a-button>
            </a-form-item>
          </a-card>

          <!-- Pharmacy: shown when the shop is a pharmacy, or the product already has pharmacy details -->
          <a-card v-if="advanced && (addons.pharmacy || hasPharmacyData)" size="small" :title="$t('Pharmacy_Details')" style="margin-bottom: 16px">
            <a-alert type="info" show-icon :message="$t('Pharmacy_Batch_Expiry_Note')" style="margin-bottom: 16px" />
            <a-row :gutter="16">
              <a-col :xs="24" :md="8">
                <a-form-item :label="$t('Generic_Name')"><a-input v-model:value="product.generic_name" /></a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Strength')"><a-input v-model:value="product.strength" /></a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Dosage_Form')"><a-input v-model:value="product.dosage_form" /></a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Pack_Size')"><a-input v-model:value="product.pack_size" /></a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Manufacturer')"><a-input v-model:value="product.manufacturer" /></a-form-item>
              </a-col>
              <a-col :xs="12" :md="8">
                <a-form-item :label="$t('Drug_Schedule')"><a-input v-model:value="product.drug_schedule" /></a-form-item>
              </a-col>
              <a-col :span="24">
                <a-checkbox v-model:checked="product.prescription_required">{{ $t('Prescription_Required') }}</a-checkbox>
              </a-col>
            </a-row>
          </a-card>

          <a-card size="small" style="margin-bottom: 16px">
            <a-form-item :label="$t('Note')" style="margin-bottom: 0">
              <a-textarea v-model:value="product.note" :rows="3" :placeholder="$t('Afewwords')" />
            </a-form-item>
          </a-card>
        </a-col>

        <!-- ================= RIGHT COLUMN ================= -->
        <a-col :xs="24" :xl="8">
          <!-- Gallery (legacy has no separate main-image picker: the gallery
               image flagged ★ is the product's main image) -->
          <a-card size="small" :title="$t('ProductImagesGallery')" style="margin-bottom: 16px">
            <a-upload
              :file-list="[]" :before-upload="f => { addGalleryFile(f); return false; }"
              accept="image/*" multiple
            >
              <a-button><UploadOutlined /> {{ $t('Choose_files') }}</a-button>
            </a-upload>
            <div v-if="gallery.length" class="gallery">
              <div v-for="(g, i) in gallery" :key="g._uid" class="gallery-tile" :class="{ main: g.is_main }">
                <img :src="g.url" />
                <div class="gallery-actions">
                  <a-tooltip :title="$t('image')">
                    <a-button size="small" :type="g.is_main ? 'primary' : 'default'" @click="setMain(i)">★</a-button>
                  </a-tooltip>
                  <a-button size="small" :disabled="i === 0" @click="moveGallery(i, -1)">↑</a-button>
                  <a-button size="small" :disabled="i === gallery.length - 1" @click="moveGallery(i, 1)">↓</a-button>
                  <a-button size="small" danger @click="removeGallery(i)">×</a-button>
                </div>
              </div>
            </div>
          </a-card>

          <!-- Flags -->
          <a-card size="small" :title="$t('Status')" style="margin-bottom: 16px">
            <a-space direction="vertical" size="small" style="width: 100%">
              <a-checkbox v-model:checked="product.is_active">{{ $t('Active') }}</a-checkbox>
              <a-checkbox v-if="advanced" v-model:checked="product.not_selling">{{ $t('This_Product_Not_For_Selling') }}</a-checkbox>
              <a-checkbox v-if="advanced && showSerialTracking && product.type === 'is_single'" v-model:checked="product.is_imei">
                {{ $t('Track_Serial_IMEI') }}
              </a-checkbox>
              <a-checkbox v-if="advanced && product.type === 'is_single'" v-model:checked="product.is_batch_tracked">
                {{ $t('Track_Batches_Expiry') }} ({{ $t('Pharmacy_Mode') }})
              </a-checkbox>
              <a-divider style="margin: 8px 0" />
              <a-checkbox v-if="advanced" v-model:checked="product.is_featured">{{ $t('Featured_Product') }}</a-checkbox>
              <a-checkbox v-model:checked="product.hide_from_online_store">{{ $t('Hide_From_Online_Store') }}</a-checkbox>
              <a-checkbox v-if="advanced" v-model:checked="product.is_returnable">{{ $t('Is_Returnable') }}</a-checkbox>
              <a-checkbox v-if="advanced" v-model:checked="product.is_classified">{{ $t('Sold_As_Classified') }}</a-checkbox>
            </a-space>
          </a-card>

          <!-- Pre-order -->
          <a-card v-if="advanced" size="small" :title="$t('PreOrder')" style="margin-bottom: 16px">
            <a-checkbox v-model:checked="product.is_preorder">{{ $t('Enable_Preorder') }}</a-checkbox>
            <template v-if="product.is_preorder">
              <a-checkbox v-model:checked="product.preorder_always" style="display: block; margin: 10px 0 0">
                {{ $t('Always_Preorder') }}
              </a-checkbox>
              <a-form-item :label="$t('Preorder_Available_Date')" style="margin-top: 12px">
                <a-input v-model:value="product.preorder_available_date" type="date" />
              </a-form-item>
              <a-form-item :label="$t('Preorder_Limit')">
                <a-input-number v-model:value="product.preorder_limit" :min="0" style="width: 100%" />
              </a-form-item>
              <a-form-item :label="$t('Preorder_Note')" style="margin-bottom: 0">
                <a-textarea v-model:value="product.preorder_note" :rows="2" />
              </a-form-item>
            </template>
          </a-card>

          <!-- Warranty / guarantee: electronics shops, or products that already have one -->
          <a-card v-if="advanced && (addons.electronics || hasWarrantyData)" size="small" :title="$t('Warranty_Guarantee_Tracking')">
            <a-row :gutter="12">
              <a-col :span="12">
                <a-form-item :label="$t('Warranty_Period')">
                  <a-input-number v-model:value="product.warranty_period" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label=" ">
                  <a-select v-model:value="product.warranty_unit" :options="periodUnits" />
                </a-form-item>
              </a-col>
              <a-col :span="24">
                <a-form-item :label="$t('WarrantyTerms')">
                  <a-input v-model:value="product.warranty_terms" :placeholder="$t('Enter_warranty_terms')" />
                </a-form-item>
              </a-col>
              <a-col :span="24">
                <a-checkbox v-model:checked="product.has_guarantee">{{ $t('HasGuarantee') }}</a-checkbox>
              </a-col>
              <template v-if="product.has_guarantee">
                <a-col :span="12" style="margin-top: 12px">
                  <a-form-item :label="$t('Guarantee_Period')">
                    <a-input-number v-model:value="product.guarantee_period" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="12" style="margin-top: 12px">
                  <a-form-item label=" ">
                    <a-select v-model:value="product.guarantee_unit" :options="periodUnits" />
                  </a-form-item>
                </a-col>
              </template>
            </a-row>
          </a-card>
        </a-col>
      </a-row>

      <div style="display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px">
        <a-button size="large" @click="$router.push('/products')">{{ $t('Cancel') }}</a-button>
        <a-button type="primary" size="large" :loading="submitting" @click="submit">{{ $t('submit') }}</a-button>
      </div>
    </a-form>

    <!-- ===== Quick-create modals ===== -->
    <a-modal v-model:open="quickCategoryOpen" :title="$t('Add') + ' ' + $t('Categorie')" :confirm-loading="quickBusy" @ok="saveQuickCategory">
      <a-form layout="vertical" style="margin-top: 12px">
        <a-form-item :label="$t('Code')"><a-input v-model:value="quickCategory.code" /></a-form-item>
        <a-form-item :label="$t('Name')"><a-input v-model:value="quickCategory.name" /></a-form-item>
      </a-form>
    </a-modal>

    <a-modal v-model:open="quickBrandOpen" :title="$t('Add') + ' ' + $t('Brand')" :confirm-loading="quickBusy" @ok="saveQuickBrand">
      <a-form layout="vertical" style="margin-top: 12px">
        <a-form-item :label="$t('Name')"><a-input v-model:value="quickBrand.name" /></a-form-item>
        <a-form-item :label="$t('Description')"><a-textarea v-model:value="quickBrand.description" :rows="2" /></a-form-item>
      </a-form>
    </a-modal>

    <!-- Same fields as the Units page modal (pages/Units.vue): name, short
         name, optional base unit and, when derived, operator + value. -->
    <a-modal v-model:open="quickUnitOpen" :title="$t('Add') + ' ' + $t('Unit')" :confirm-loading="quickBusy" @ok="saveQuickUnit">
      <a-form layout="vertical" style="margin-top: 12px">
        <a-form-item :label="$t('Name')" required><a-input v-model:value="quickUnit.name" /></a-form-item>
        <a-form-item :label="$t('ShortName')" required><a-input v-model:value="quickUnit.ShortName" /></a-form-item>
        <a-form-item :label="$t('BaseUnit')">
          <a-select
            v-model:value="quickUnit.base_unit" allow-clear show-search option-filter-prop="label"
            :options="unitOptions" :placeholder="$t('BaseUnit')"
          />
        </a-form-item>
        <!-- Operator only applies when this unit derives from a base unit. -->
        <template v-if="quickUnit.base_unit">
          <a-form-item :label="$t('Operator')">
            <a-select
              v-model:value="quickUnit.operator"
              :options="[{ value: '*', label: '* (multiply)' }, { value: '/', label: '/ (divide)' }]"
            />
          </a-form-item>
          <a-form-item :label="$t('OperationValue')">
            <a-input-number v-model:value="quickUnit.operator_value" style="width: 100%" :min="0" />
          </a-form-item>
        </template>
      </a-form>
    </a-modal>

    <a-modal v-model:open="quickLocationOpen" :title="$t('Add') + ' ' + $t('Location')" :confirm-loading="quickBusy" @ok="saveQuickLocation">
      <a-form layout="vertical" style="margin-top: 12px">
        <a-form-item :label="$t('Code')"><a-input v-model:value="quickLocation.code" /></a-form-item>
        <a-form-item :label="$t('Name')"><a-input v-model:value="quickLocation.name" /></a-form-item>
      </a-form>
    </a-modal>

    <a-modal v-model:open="newAttrOpen" :title="labels.newAttribute" :confirm-loading="newAttrSaving" @ok="saveNewAttribute">
      <a-form layout="vertical" style="margin-top: 12px">
        <a-form-item :label="labels.attributeName" required>
          <a-input v-model:value="newAttr.name" :maxlength="100" :placeholder="labels.attributeNamePlaceholder" @press-enter="saveNewAttribute" />
        </a-form-item>
        <a-form-item :label="labels.attributeType">
          <a-radio-group v-model:value="newAttr.type" button-style="solid">
            <a-radio-button value="select">{{ labels.typeSelect }}</a-radio-button>
            <a-radio-button value="color">{{ labels.typeColor }}</a-radio-button>
          </a-radio-group>
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Product create/edit — FULL parity with legacy Add_product.vue (4,718 lines)
 * and Edit_product.vue (4,211 lines); only the presentation is new.
 *
 * Bootstrap: GET products/create → {categories, subcategories, brands,
 * size_guides, units, warehouses (id/name/qte), warehouse_locations,
 * show_product_gtin, show_serial_tracking, enable_multi_pack_selling}.
 * Edit: GET products/{id}/edit → {product (+ProductVariant, packs, tags,
 * faqs, product_images, assigned_category_ids/assigned_subcategory_ids),
 * categories, all_subcategories, brands, size_guides, units, units_sub,
 * warehouses, warehouse_locations, product_warehouse_locations, materiels}.
 *
 * Save is multipart, and the two legacy payloads differ — both reproduced:
 *  - create POST products: variants as a JSON string, warehouses JSON
 *    {wid:{qte, warehouse_location_id}}, product_gallery_json {main_index}
 *  - edit POST products/{id} + _method=put: variants as bracket fields
 *    variants[i][key], warehouse_locations JSON {wid:{warehouse_location_id}},
 *    product_gallery_json {remove, order, main_id, main_pending_index}
 * Both send: every scalar product field, multi_category_ids /
 * multi_subcategory_ids, materiels (combo), packs (feature on: single = flat
 * list, variant = per-variant rows tagged product_variant_id/variant_name),
 * tags, faqs, gallery_images[], variant_images[i], image.
 * is_variant is derived: true only when type is_variant AND variants exist.
 * Legacy also mirrors the first picked category/subcategory into the legacy
 * scalar category_id / sub_category_id columns (syncLegacyCategoryFields).
 */
import { ref, computed, onMounted, nextTick } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { UploadOutlined, PlusOutlined, DeleteOutlined, ShopOutlined, ReloadOutlined, AppstoreAddOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import ProductScanModal from '../../components/ProductScanModal.vue';
import http from '../../lib/http';
import { barcodeValueError, generateBarcodeValue } from '../../lib/barcodeSymbology';
import { apiError } from '../../lib/apiError';
import { useAuthStore } from '../../stores/auth';

const { t, locale } = useI18n();
const advanced = ref(false);
const labels = computed(() => locale.value === 'ar' ? {
  advanced: 'إعدادات إضافية', hideAdvanced: 'إخفاء الإعدادات الإضافية',
  variants: 'المتغيرات', addVariant: 'إضافة متغير', photo: 'الصورة',
  categoryDefault: 'دليل التصنيف', guideHelp: 'اختار دليل خاص لو الموديل له قياسات مختلفة.',
  legacyVariant: 'اسم المتغير', variantRequired: 'اختار قيمة لكل خاصية، أو اكتب اسم المتغير.',
  axes: 'المنتج بيختلف في إيه؟', axesHelp: 'اختار لحد ٣ خصائص، زي اللون والمقاس، أو السعة، أو النكهة والحجم.',
  axesPlaceholder: 'اختار الخصائص', newAttribute: 'خاصية جديدة', manageAttributes: 'إدارة الخصائص',
  gridHint: 'اختار أو اكتب القيم لكل خاصية، وكل التركيبات اللي مش موجودة هتتضاف مرة واحدة.',
  gridValuesPlaceholder: 'اكتب القيم وافصل بينها بفاصلة', axesMax: 'أقصى عدد ٣ خصائص.',
  attributeName: 'اسم الخاصية', attributeNamePlaceholder: 'مثلًا: السعة، النكهة، الحجم',
  attributeType: 'نوعها', typeSelect: 'قائمة قيم', typeColor: 'ألوان',
  specs: 'المواصفات', specsHelp: 'حاجات ثابتة في المنتج كله، زي الخامة أو بلد المنشأ أو الوزن. بتظهر في صفحة المنتج وفلاتر المتجر.',
  addSpec: 'إضافة مواصفة', specAttribute: 'الخاصية', specValue: 'القيمة',
  packBarcode: 'باركود العبوة', packBarcodeOwn: 'كود الصنف', packBarcodePlaceholder: 'امسح أو اكتب باركود الكرتونة',
  packsHelp: 'العبوة الأساسية هي القطعة. لكل عبوة تانية (علبة، كرتونة) عدد القطع وسعرها، ولو ليها باركود: مسحه في نقطة البيع بيبيع العبوة كلها.',
  tierPrices: 'أسعار الشرائح',
  tierPricesHelp: 'سعر خاص للصنف ده لكل شريحة (جملة، موزعين…). سيبه فاضي والشريحة تحسب سعرها من الخصم بتاعها (الرقم الباهت). ميقلش عن أقل سعر بيع. العبوات (كرتونة…) بتفضل بسعرها.',
  tierAuto: 'تلقائي', variant: 'المتغير',
} : {
  advanced: 'More settings', hideAdvanced: 'Hide more settings',
  variants: 'Variants', addVariant: 'Add variant', photo: 'Image',
  categoryDefault: 'Category guide', guideHelp: 'Choose a guide if this style uses different measurements.',
  legacyVariant: 'Variant name', variantRequired: 'Choose a value for every attribute, or enter a variant name.',
  axes: 'What does the product vary by?', axesHelp: 'Pick up to 3 attributes, e.g. color and size, capacity, or flavour and volume.',
  axesPlaceholder: 'Pick attributes', newAttribute: 'New attribute', manageAttributes: 'Manage attributes',
  gridHint: 'Pick or type the values of each attribute; every missing combination is added at once.',
  gridValuesPlaceholder: 'Type values separated by commas', axesMax: 'At most 3 attributes.',
  attributeName: 'Attribute name', attributeNamePlaceholder: 'e.g. Capacity, Flavour, Volume',
  attributeType: 'Type', typeSelect: 'List of values', typeColor: 'Colors',
  specs: 'Specs', specsHelp: 'Things that are the same for the whole product, like material, country of origin or weight. Shown on the product page and in the store filters.',
  addSpec: 'Add spec', specAttribute: 'Attribute', specValue: 'Value',
  packBarcode: 'Pack barcode', packBarcodeOwn: 'Item code', packBarcodePlaceholder: 'Scan or type the carton barcode',
  packsHelp: 'The default pack is one piece. Each other pack (box, carton) has its piece count and price; with a barcode, scanning it at the till sells the whole pack.',
  tierPrices: 'Price levels',
  tierPricesHelp: 'This item\'s own price for each level (wholesale, dealers…). Leave it empty and the level works its price out from its discount (the grey number). Not below the minimum price. Packs (carton…) keep their own price.',
  tierAuto: 'Auto', variant: 'Variant',
});
const route = useRoute();
const router = useRouter();

const id = computed(() => route.params.id);
const isEdit = computed(() => !!id.value);

const loadingRecord = ref(true);
const submitting = ref(false);
const formRef = ref();
const codeExists = ref('');

const categories = ref([]);
const subcategories = ref([]);
const brands = ref([]);
const sizeGuides = ref([]);
const units = ref([]);
const subUnits = ref([]);
const warehouses = ref([]);
const locationsByWarehouse = ref({});
const showGtin = ref(true);
const showSerialTracking = ref(false);
// Business-type add-ons (System Settings → Features): visibility only; hidden
// fields keep their values and are still sent on save.
const addons = ref({ clothing: true, pharmacy: true, electronics: true, auto_parts: false });
const hasPharmacyData = computed(() => ['generic_name', 'strength', 'dosage_form', 'pack_size', 'manufacturer', 'drug_schedule']
  .some(k => String(product.value[k] ?? '').trim()) || !!product.value.prescription_required);
const hasWarrantyData = computed(() => !!product.value.warranty_period || !!String(product.value.warranty_terms ?? '').trim()
  || !!product.value.has_guarantee);
const enableMultiPack = ref(false);

const gallery = ref([]);          // {_uid, url, is_main, sort_order, _file?, id?}
const galleryRemoveIds = ref([]);
let gallerySeed = 0;

const variants = ref([]);
const variantTag = ref('');

// Variant axes (attribute ids, in order) and the shop's attributes with their values.
const catalogAttributes = ref([]);
const axes = ref([]);
const quick = ref({});
const auth = useAuthStore();
const canManageAttributes = computed(() => auth.can('products_edit'));
const attrById = computed(() => new Map(catalogAttributes.value.map(a => [a.id, a])));
const axisAttrs = computed(() => axes.value.map(id => attrById.value.get(id)).filter(Boolean));
const axisOptions = computed(() => catalogAttributes.value.map(a => ({
  value: a.id, label: attrLabel(a),
  disabled: (axes.value.length >= MAX_AXES && !axes.value.includes(a.id)) || specs.value.some(r => r.attribute_id === a.id),
})));

// Specs: rows of {attribute_id, value}. An attribute is either a variant axis or a spec.
const specs = ref([]);
let specSeq = 0;
// `auto` rows were filled in for the user (clothing defaults, category
// template); while still empty, picking another category may replace them.
function addSpec(attributeId = null, value = '', auto = false) {
  specs.value.push({ key: ++specSeq, attribute_id: attributeId, value, auto });
}
function specAttrOptions(row) {
  const taken = new Set([
    ...specs.value.filter(r => r !== row).map(r => r.attribute_id),
    ...(product.value.type === 'is_variant' ? axes.value : []),
  ]);
  return catalogAttributes.value.filter(a => !taken.has(a.id)).map(a => ({ value: a.id, label: attrLabel(a) }));
}
function specValueOptions(row) {
  const attr = attrById.value.get(row.attribute_id);
  return attr ? cleanList((attr.values || []).map(v => v.value)).map(value => ({ value, label: value })) : [];
}
/** New product: start with «الخامة» and «الموسم» for clothing shops (empty rows are not saved). */
function defaultSpecs() {
  if (specs.value.length || !addons.value.clothing) return;
  for (const code of ['material', 'season']) {
    const attr = catalogAttributes.value.find(a => a.code === code);
    if (attr) addSpec(attr.id, '', true);
  }
}

/**
 * The first category's template («قالب المنتج»): fills in its variant
 * attributes when none are chosen yet, and adds its specs as empty rows.
 * Never replaces what the user chose; only what an earlier template filled.
 */
let templateCategory = null;
let templateAxes = null;
function applyCategoryTemplate() {
  const first = product.value.assigned_category_ids?.[0];
  if (first === undefined || String(first) === String(templateCategory)) return;
  templateCategory = first;
  const template = categories.value.find(c => String(c.id) === String(first))?.template;
  if (!template) return;
  const known = id => attrById.value.has(id);

  const filledByTemplate = templateAxes !== null && JSON.stringify(axes.value) === templateAxes;
  if ((!axes.value.length || filledByTemplate) && !variants.value.length) {
    const next = template.axes.filter(id => known(id) && !specs.value.some(r => r.attribute_id === id && String(r.value ?? '').trim()));
    if (next.length || filledByTemplate) {
      axes.value = next.slice(0, MAX_AXES);
      templateAxes = JSON.stringify(axes.value);
    }
  }

  const wanted = template.specs.filter(id => known(id) && !axes.value.includes(id));
  specs.value = specs.value.filter(r => !(r.auto && !String(r.value ?? '').trim() && !wanted.includes(r.attribute_id))
    && !(axes.value.includes(r.attribute_id) && !String(r.value ?? '').trim()));
  wanted.forEach(id => {
    if (!specs.value.some(r => r.attribute_id === id)) addSpec(id, '', true);
  });
}
const MAX_AXES = 3;
const materiels = ref([]);
const comboProducts = ref([]);
const comboQuery = ref('');
const packs = ref([]);

// ===== Price levels (شرائح الأسعار): the item's own price per level =====
const priceTiers = ref([]);
const tierPrices = ref({}); // single product: { tierId: price }; variants keep row.tier_prices
const tierColumns = computed(() => [
  { title: labels.value.variant, key: 'variant', fixed: 'left' },
  ...priceTiers.value.map(t => ({ title: t.name, key: `tier-${t.id}`, tierId: t.id, tier: t, width: 140 })),
]);
function setTierPrice(target, tierId, val) {
  if (val === null || val === undefined || val === '') delete target[tierId];
  else target[tierId] = val;
}
/** The level's formula price (what an empty field means), like the server. */
function tierPlaceholder(tier, retail, wholesale, min) {
  const base = tier.price_type === 'wholesale' && Number(wholesale) > 0 ? Number(wholesale) : Number(retail) || 0;
  if (!(base > 0)) return labels.value.tierAuto;
  let price = Math.round(base * (1 - Math.min(100, Math.max(0, Number(tier.discount_pct) || 0)) / 100) * 100) / 100;
  if (Number(min) > 0 && price < Number(min)) price = Number(min);
  return `${labels.value.tierAuto}: ${price}`;
}
function tierPriceRows() {
  const rows = [];
  if (product.value.type === 'is_single') {
    Object.entries(tierPrices.value).forEach(([tierId, price]) => rows.push({ tier_id: Number(tierId), price }));
  } else if (product.value.type === 'is_variant') {
    variants.value.forEach(v => Object.entries(v.tier_prices || {}).forEach(([tierId, price]) =>
      rows.push({ tier_id: Number(tierId), price, product_variant_id: v.id || null, variant_name: v.text })));
  }
  return rows;
}
async function loadPriceTiers() {
  try {
    const data = await http.get('customer-tiers');
    priceTiers.value = (data?.tiers || []).filter(t => t.is_active);
  } catch (e) { priceTiers.value = []; }
}
const tags = ref([]);
const faqs = ref([]);
const warehouseRows = ref({});

const periodUnits = computed(() => [
  { value: 'days', label: t('Days') },
  { value: 'months', label: t('Months') },
  { value: 'years', label: t('Years') },
]);

const product = ref({
  type: 'is_variant',
  name: '', code: '', gtin: '', points: 0, Type_barcode: 'CODE128',
  cost: null, price: null, wholesale_price: null, min_price: null,
  brand_id: undefined, category_id: '', sub_category_id: '',
  assigned_category_ids: [], assigned_subcategory_ids: [],
  TaxNet: 0, tax_method: '1', discount_method: '1', discount: 0,
  unit_id: undefined, unit_sale_id: undefined, unit_purchase_id: undefined,
  stock_alert: 0, weight: null, length: null, width: null, height: null,
  // carried through untouched like legacy (server sets it from the gallery's
  // main image); there is no separate main-image picker in either UI
  image: '',
  note: '',
  is_variant: false, is_imei: false, not_selling: false, is_active: true,
  is_featured: false, hide_from_online_store: false, is_returnable: true,
  is_classified: false,
  is_preorder: false, preorder_always: false, preorder_available_date: '',
  preorder_limit: '', preorder_note: '',
  is_batch_tracked: false, shelf_life_days: '',
  generic_name: '', strength: '', dosage_form: '', pack_size: '',
  manufacturer: '', prescription_required: false, drug_schedule: '',
  size_guide_id: null, material: '', season: '',
  warranty_period: null, warranty_unit: 'months', warranty_terms: '',
  has_guarantee: false, guarantee_period: null, guarantee_unit: 'months',
});

/* ---------------- options ---------------- */
const categoryGuide = computed(() => categories.value.find(category =>
  String(category.id) === String(product.value.assigned_category_ids?.[0])
)?.size_guide?.name);
const categoryOptions = computed(() => categories.value.map(c => ({ value: c.id, label: c.name })));
const subcategoryOptions = computed(() => {
  const picked = new Set((product.value.assigned_category_ids || []).map(String));
  if (!picked.size) return [];
  const catName = cid => (categories.value.find(c => String(c.id) === String(cid)) || {}).name || '';
  return subcategories.value
    .filter(s => picked.has(String(s.category_id)))
    .map(s => ({ value: s.id, label: catName(s.category_id) ? `${s.name} (${catName(s.category_id)})` : s.name }));
});
const brandOptions = computed(() => brands.value.map(b => ({ value: b.id, label: b.name })));
const unitOptions = computed(() => units.value.map(u => ({ value: u.id, label: u.name })));
const subUnitOptions = computed(() => subUnits.value.map(u => ({ value: u.id, label: u.name })));
const comboOptions = computed(() => {
  const q = comboQuery.value.trim().toLowerCase();
  const list = q
    ? comboProducts.value.filter(p =>
      String(p.name || '').toLowerCase().includes(q) || String(p.code || '').toLowerCase().includes(q))
    : comboProducts.value.slice(0, 20);
  return list.map(p => ({ value: p.code, label: `${p.name} (${p.code})` }));
});
const comboTotalCost = computed(() =>
  materiels.value.reduce((s, m) => s + Number(m.cost || 0) * Number(m.quantity || 0), 0));

// Types priced on the product itself. Variants carry their own wholesale/min
// per row in the variants table, so the product-level fields don't apply there.
const hasTieredPricing = computed(() =>
  product.value.type === 'is_single' || product.value.type === 'is_service');

const variantColumns = computed(() => [
  { title: labels.value.photo, key: 'image', width: 80 },
  { title: t('Code'), key: 'code', width: 130 },
  ...(advanced.value && showGtin.value ? [{ title: t('Barcode_GTIN'), key: 'gtin', width: 130 }] : []),
  ...axisAttrs.value.map(attr => ({ title: attrLabel(attr), key: `axis-${attr.id}`, attr, width: 140 })),
  ...(axisAttrs.value.length ? [] : [{ title: t('Name'), key: 'text', width: 170 }]),
  { title: t('Cost'), key: 'cost', width: 110 },
  { title: t('Price'), key: 'price', width: 110 },
  ...(advanced.value ? [
    { title: t('Wholesale_Price'), key: 'wholesale', width: 120 },
    { title: t('Min_Selling_Price'), key: 'min_price', width: 120 },
  ] : []),
  { title: '', key: 'action', width: 50 },
]);
const materielColumns = computed(() => [
  { title: t('Code'), dataIndex: 'code', key: 'code' },
  { title: t('ProductName'), dataIndex: 'name', key: 'name' },
  { title: t('Cost'), dataIndex: 'cost', key: 'cost', align: 'right' },
  { title: t('Quantity'), key: 'quantity', width: 110 },
  { title: t('Total'), key: 'total', align: 'right' },
  { title: '', key: 'action', width: 50 },
]);
const packColumns = computed(() => [
  { title: t('Name'), key: 'name' },
  { title: labels.value.packBarcode, key: 'barcode', width: 190 },
  { title: t('Quantity'), key: 'multiplier', width: 110 },
  { title: t('Price'), key: 'price', width: 130 },
  { title: t('Status'), key: 'is_active', width: 90 },
  { title: '', key: 'action', width: 90 },
]);

const rules = computed(() => ({
  type: [{ required: true, message: t('Field_is_required') }],
  name: [{ required: true, message: t('Field_is_required') }],
  code: [
    { required: true, message: t('Field_is_required') },
    {
      validator: (_rule, value) => {
        const err = barcodeValueError(product.value.Type_barcode, value);
        return err ? Promise.reject(t(err)) : Promise.resolve();
      },
      trigger: 'change',
    },
  ],
  Type_barcode: [{ required: true, message: t('Field_is_required') }],
  assigned_category_ids: [{ required: true, message: t('Field_is_required') }],
  tax_method: [{ required: true, message: t('Field_is_required') }],
  discount_method: [{ required: true, message: t('Field_is_required') }],
  ...(product.value.type === 'is_service' ? {} : { unit_id: [{ required: true, message: t('Field_is_required') }] }),
  ...(product.value.type === 'is_variant' ? {} : { price: [{ required: true, message: t('Field_is_required') }] }),
  ...(product.value.type === 'is_single' ? { cost: [{ required: true, message: t('Field_is_required') }] } : {}),
}));

/* ---------------- behaviour ---------------- */
function generateCode() {
  product.value.code = generateBarcodeValue(product.value.Type_barcode);
  formRef.value?.validate(['code']).catch(() => {});
}

function generateVariantCode(variant) {
  variant.code = generateBarcodeValue(product.value.Type_barcode);
}
function onSymbologyChange() {
  // The same code may be valid for one symbology and not another.
  if (product.value.code) formRef.value?.validate(['code']).catch(() => {});
}
function onCodeScan(code) {
  product.value.code = code;
  codeExists.value = '';
}
function onTypeChange(type) {
  if (type === 'is_combo' && !comboProducts.value.length) loadComboProducts();
  if (type === 'is_single' && enableMultiPack.value) ensureDefaultPack();
  if (type === 'is_variant' && enableMultiPack.value) variants.value.forEach(ensureVariantDefaultPack);
}
function onCategoriesChange() {
  applyCategoryTemplate();
  // drop subcategories whose parent category is no longer selected (legacy prune)
  const picked = new Set((product.value.assigned_category_ids || []).map(String));
  product.value.assigned_subcategory_ids = (product.value.assigned_subcategory_ids || [])
    .filter(sid => {
      const sc = subcategories.value.find(s => String(s.id) === String(sid));
      return sc && picked.has(String(sc.category_id));
    });
}
async function loadSubUnits(baseUnitId) {
  if (!baseUnitId) { subUnits.value = []; return; }
  try {
    subUnits.value = (await http.get('get_sub_units_by_base', { id: baseUnitId })) || [];
  } catch (e) { subUnits.value = []; }
}
function onBaseUnitChange(value) {
  product.value.unit_sale_id = undefined;
  product.value.unit_purchase_id = undefined;
  loadSubUnits(value);
}

/* variants */
const norm = value => String(value ?? '').trim().toLowerCase();
// Trimmed, blank-free, case-insensitive unique list keeping the typed order.
const cleanList = list => [...new Map((list || [])
  .map(value => String(value ?? '').trim())
  .filter(Boolean)
  .map(value => [value.toLowerCase(), value])).values()];

function attrLabel(attr) {
  const name = (locale.value === 'en' && attr.name_en) || attr.name;
  return attr.unit ? `${name} (${attr.unit})` : name;
}

/** Known values of an attribute: the shop's list, then what this form's rows already use. */
function valueOptions(attr) {
  const known = (attr.values || []).map(v => v.value);
  const used = variants.value.map(v => v.options?.[attr.id]);
  return cleanList([...known, ...used]).map(value => ({ value, label: value }));
}
const filterValue = (input, option) => norm(option?.value).includes(norm(input));

function hexFor(attr, value) {
  const hit = (attr.values || []).find(v => norm(v.value) === norm(value));
  return hit?.hex || '';
}

function updateVariantLabel(variant) {
  if (!axisAttrs.value.length) return;
  const values = axisAttrs.value.map(a => String(variant.options?.[a.id] ?? '').trim());
  if (values.every(Boolean)) variant.text = values.join(' / ');
}

function setOption(variant, attrId, value) {
  variant.options = { ...(variant.options || {}), [attrId]: value ?? '' };
  updateVariantLabel(variant);
}

function onAxesChange(value) {
  if (value.length > MAX_AXES) {
    axes.value = value.slice(0, MAX_AXES);
    message.warning(labels.value.axesMax);
  }
  variants.value.forEach(v => {
    v.options = { ...(v.options || {}) };
    updateVariantLabel(v);
  });
}

const comboKey = values => values.map(norm).join('|');
const existingCombos = computed(() => new Set(variants.value.map(v =>
  comboKey(axisAttrs.value.map(a => v.options?.[a.id])))));

function newRow(options, text, previous, cost, price) {
  const row = {
    var_id: variants.value.reduce((max, v) => Math.max(max, Number(v.var_id) || 0), 0) + 1,
    text, options, code: '', gtin: '',
    cost: cost ?? previous?.cost ?? '', price: price ?? previous?.price ?? '',
    wholesale: previous?.wholesale ?? '', min_price: previous?.min_price ?? '',
  };
  generateVariantCode(row);
  if (enableMultiPack.value) ensureVariantDefaultPack(row);
  return row;
}

// Enter in a quick-add box: let a highlighted suggestion land in the box first.
const addVariantSoon = () => nextTick(addVariant);

function addVariant() {
  const previous = variants.value.at(-1);
  if (!axisAttrs.value.length) {
    const text = variantTag.value.trim();
    if (!text) { message.warning(labels.value.variantRequired); return; }
    if (variants.value.some(v => norm(v.text) === norm(text))) { message.warning(t('VariantDuplicate')); return; }
    variants.value.push(newRow({}, text, previous));
    variantTag.value = '';
    return;
  }
  const values = axisAttrs.value.map(a => String(quick.value[a.id] ?? '').trim());
  if (!values.every(Boolean)) { message.warning(labels.value.variantRequired); return; }
  if (existingCombos.value.has(comboKey(values))) { message.warning(t('VariantDuplicate')); return; }
  const options = Object.fromEntries(axisAttrs.value.map((a, i) => [a.id, values[i]]));
  variants.value.push(newRow(options, values.join(' / '), previous));
  // Keep the first value (e.g. the colour) to add its other sizes quickly.
  quick.value = axisAttrs.value.length > 1 ? { [axisAttrs.value[0].id]: values[0] } : {};
}

/* combination builder: every missing combination of the chosen values at once */
const SIZE_PRESETS = [['S', 'M', 'L', 'XL', 'XXL'], ['38', '40', '42', '44', '46']];
const gridOpen = ref(false);
const gridValues = ref({});
const gridCost = ref(null);
const gridPrice = ref(null);

const gridCombos = computed(() => {
  const lists = axisAttrs.value.map(a => cleanList(gridValues.value[a.id]));
  if (!lists.length || lists.some(list => !list.length)) return [];
  let combos = [[]];
  for (const list of lists) combos = combos.flatMap(prefix => list.map(value => [...prefix, value]));
  return combos.slice(0, 500).map(values => ({ values, key: comboKey(values), exists: existingCombos.value.has(comboKey(values)) }));
});
const newCombinations = computed(() => gridCombos.value.filter(c => !c.exists));

function toggleGrid() {
  gridOpen.value = !gridOpen.value;
  if (!gridOpen.value) return;
  // Start from what the product already has, and the last row's prices.
  axisAttrs.value.forEach(a => {
    if (!gridValues.value[a.id]?.length) gridValues.value[a.id] = cleanList(variants.value.map(v => v.options?.[a.id]));
  });
  const previous = variants.value.at(-1);
  if (gridCost.value === null) gridCost.value = Number(previous?.cost ?? product.value.cost) || null;
  if (gridPrice.value === null) gridPrice.value = Number(previous?.price ?? product.value.price) || null;
}

function addPreset(attrId, preset) {
  gridValues.value[attrId] = cleanList([...(gridValues.value[attrId] || []), ...preset]);
}

function generateCombinations() {
  const combos = newCombinations.value;
  if (!combos.length) {
    message.info(t('No_New_Combinations'));
    return;
  }
  // The server refuses a variant without cost or price (0 included).
  if (!(Number(gridCost.value) > 0) || !(Number(gridPrice.value) > 0)) {
    message.warning(t('Enter_Default_Cost_Price'));
    return;
  }
  const previous = variants.value.at(-1);
  const usedCodes = new Set(variants.value.map(v => String(v.code ?? '')));
  combos.forEach(({ values }) => {
    const options = Object.fromEntries(axisAttrs.value.map((a, i) => [a.id, values[i]]));
    const row = newRow(options, values.join(' / '), previous, gridCost.value, gridPrice.value);
    let tries = 0;
    while (usedCodes.has(String(row.code)) && ++tries < 10) generateVariantCode(row);
    usedCodes.add(String(row.code));
    variants.value.push(row);
  });
  message.success(t('Combinations_Added', { n: combos.length }));
}

/* a new attribute without leaving the form */
const newAttrOpen = ref(false);
const newAttrSaving = ref(false);
const newAttr = ref({ name: '', type: 'select' });

let newAttrTarget = 'axes';
function openNewAttribute(target = 'axes') {
  newAttrTarget = target;
  newAttr.value = { name: '', type: 'select' };
  newAttrOpen.value = true;
}

async function loadCatalogAttributes() {
  try {
    catalogAttributes.value = (await http.get('catalog_attributes')).attributes || [];
  } catch (e) { /* the form still works with what it has */ }
}

async function saveNewAttribute() {
  const name = newAttr.value.name.trim();
  if (!name) { message.warning(t('Field_is_required')); return; }
  newAttrSaving.value = true;
  try {
    const { id: newId } = await http.post('catalog_attributes', { name, type: newAttr.value.type, values: [] });
    await loadCatalogAttributes();
    if (newAttrTarget === 'spec') {
      addSpec(newId);
    } else if (axes.value.length < MAX_AXES) {
      axes.value = [...axes.value, newId];
      onAxesChange(axes.value);
    }
    newAttrOpen.value = false;
  } catch (e) {
    message.error(apiError(e));
  } finally {
    newAttrSaving.value = false;
  }
}

// Opening stock per (variant, warehouse) — create mode only. Quantities hang
// on the variant row itself so deleting a variant drops its stock with it.
function setVariantOpening(variant, warehouseId, value) {
  if (!variant.opening) variant.opening = {};
  variant.opening[warehouseId] = value;
}

function pickVariantImage(variant, file) {
  if (!file.type || file.type.indexOf('image/') !== 0) {
    message.warning(t('Please_select_image'));
    return;
  }
  variant.imageFile = file;
  variant.imagePreview = URL.createObjectURL(file);
}

/* combo */
async function loadComboProducts() {
  try {
    comboProducts.value = (await http.get('get_products_materiels')) || [];
  } catch (e) { comboProducts.value = []; }
}
function onComboSearch(v) { comboQuery.value = v || ''; }
function addMateriel(code) {
  const found = comboProducts.value.find(p => p.code === code);
  if (!found) return;
  if (materiels.value.some(m => m.code === found.code)) {
    message.warning('Product already added');
    return;
  }
  materiels.value.push({
    product_id: found.product_id, name: found.name, code: found.code,
    unit_name: found.unit_name, cost: found.cost, quantity: 1,
  });
  comboQuery.value = '';
}

/* packs — exactly one default pack (multiplier 1, always active) on top.
   Single products keep one flat list (packs); variant products keep one list
   per variant (v.packs). */
function ensureDefaultPack() {
  let def = packs.value.find(p => p.is_default);
  if (!def) {
    def = { id: null, name: t('Default'), multiplier: 1, price: product.value.price || 0, is_active: true, is_default: true };
    packs.value.unshift(def);
  }
  def.multiplier = 1;
  def.is_active = true;
}
function addPack() {
  ensureDefaultPack();
  packs.value.push({ id: null, name: '', barcode: '', multiplier: 1, price: 0, is_active: true, is_default: false });
}
function ensureVariantDefaultPack(v) {
  if (!Array.isArray(v.packs)) v.packs = [];
  let def = v.packs.find(p => p.is_default);
  if (!def) {
    def = { id: null, name: t('Default'), multiplier: 1, price: Number(v.price) || 0, is_active: true, is_default: true };
    v.packs.unshift(def);
  }
  def.multiplier = 1;
  def.is_active = true;
}
function addVariantPack(v) {
  ensureVariantDefaultPack(v);
  v.packs.push({ id: null, name: '', barcode: '', multiplier: 1, price: 0, is_active: true, is_default: false });
}

/* gallery */
function addGalleryFile(f) {
  gallery.value.push({
    _uid: `n-${gallerySeed++}`, url: URL.createObjectURL(f),
    is_main: false, sort_order: gallery.value.length, _file: f,
  });
  if (!gallery.value.some(g => g.is_main)) gallery.value[0].is_main = true;
}
function setMain(i) {
  gallery.value.forEach((g, idx) => { g.is_main = idx === i; });
}
function moveGallery(i, dir) {
  const j = i + dir;
  if (j < 0 || j >= gallery.value.length) return;
  const [row] = gallery.value.splice(i, 1);
  gallery.value.splice(j, 0, row);
}
function removeGallery(i) {
  const row = gallery.value[i];
  if (row.id) galleryRemoveIds.value.push(row.id);
  if (row.url && row.url.startsWith('blob:')) {
    try { URL.revokeObjectURL(row.url); } catch (e) { /* ignore */ }
  }
  gallery.value.splice(i, 1);
  if (gallery.value.length && !gallery.value.some(g => g.is_main)) gallery.value[0].is_main = true;
}

/* quick-create modals */
const quickBusy = ref(false);
const quickCategoryOpen = ref(false);
const quickBrandOpen = ref(false);
const quickUnitOpen = ref(false);
const quickLocationOpen = ref(false);
const quickCategory = ref({ name: '', code: '' });
const quickBrand = ref({ name: '', description: '' });
const quickUnit = ref({ name: '', ShortName: '', base_unit: '', operator: '*', operator_value: 1 });
const quickLocation = ref({ warehouse_id: '', code: '', name: '', is_active: true });

function openQuickCategory() { quickCategory.value = { name: '', code: '' }; quickCategoryOpen.value = true; }
function openQuickBrand() { quickBrand.value = { name: '', description: '' }; quickBrandOpen.value = true; }
function openQuickUnit() { quickUnit.value = { name: '', ShortName: '', base_unit: null, operator: '*', operator_value: 1 }; quickUnitOpen.value = true; }
function openQuickLocation(warehouseId) {
  quickLocation.value = { warehouse_id: warehouseId, code: '', name: '', is_active: true };
  quickLocationOpen.value = true;
}
async function saveQuickCategory() {
  if (!quickCategory.value.name) { message.error(t('Field_is_required')); return; }
  quickBusy.value = true;
  try {
    const resp = await http.post('categories', quickCategory.value);
    const list = await http.get('categories', { limit: -1 });
    categories.value = list.categories || list.data || list || [];
    // Select the new category right away (multi-select: append).
    const created = resp?.category
      || categories.value.find(c => c.name === quickCategory.value.name && c.code === quickCategory.value.code);
    if (created?.id) {
      const ids = product.value.assigned_category_ids || (product.value.assigned_category_ids = []);
      if (!ids.includes(created.id)) ids.push(created.id);
    }
    quickCategoryOpen.value = false;
    message.success(t('Successfully_Created'));
  } catch (e) { message.error(apiError(e)); } finally { quickBusy.value = false; }
}
async function saveQuickBrand() {
  if (!quickBrand.value.name) { message.error(t('Field_is_required')); return; }
  quickBusy.value = true;
  try {
    const resp = await http.post('brands', quickBrand.value);
    const list = await http.get('brands', { limit: -1, SortField: 'id', SortType: 'desc' });
    brands.value = list.brands || list.data || list || [];
    // Select the new brand right away.
    const created = resp?.brand || brands.value.find(b => b.name === quickBrand.value.name);
    if (created?.id) product.value.brand_id = created.id;
    quickBrandOpen.value = false;
    message.success(t('Successfully_Created'));
  } catch (e) { message.error(apiError(e)); } finally { quickBusy.value = false; }
}
async function saveQuickUnit() {
  if (!quickUnit.value.name || !quickUnit.value.ShortName) { message.error(t('Field_is_required')); return; }
  quickBusy.value = true;
  try {
    // Legacy sends '' (not null) when there is no base unit — same as Units.vue.
    const resp = await http.post('units', { ...quickUnit.value, base_unit: quickUnit.value.base_unit || '' });
    const data = await http.get('products/create');
    units.value = data.units || [];
    const created = resp?.unit
      || units.value.find(u => u.name === quickUnit.value.name && u.ShortName === quickUnit.value.ShortName);
    if (created?.id) {
      if (!quickUnit.value.base_unit) {
        // New BASE unit → select it as the product unit (clears sale/purchase
        // sub-units like a manual change would).
        product.value.unit_id = created.id;
        onBaseUnitChange(created.id);
      } else if (String(product.value.unit_id) === String(quickUnit.value.base_unit)) {
        // New sub-unit of the currently selected base → refresh the
        // sale/purchase options so it is offered immediately.
        loadSubUnits(product.value.unit_id);
      }
    }
    quickUnitOpen.value = false;
    message.success(t('Successfully_Created'));
  } catch (e) { message.error(apiError(e)); } finally { quickBusy.value = false; }
}
async function saveQuickLocation() {
  if (!quickLocation.value.code) { message.error(t('Field_is_required')); return; }
  quickBusy.value = true;
  try {
    const data = await http.post('products/warehouse_locations', quickLocation.value);
    const loc = data.location || data;
    const wid = quickLocation.value.warehouse_id;
    const label = loc.name ? `${loc.code} - ${loc.name}` : loc.code;
    if (!locationsByWarehouse.value[wid]) locationsByWarehouse.value[wid] = [];
    locationsByWarehouse.value[wid].push({ id: loc.id, label });
    quickLocationOpen.value = false;
    message.success(t('Successfully_Created'));
  } catch (e) { message.error(apiError(e)); } finally { quickBusy.value = false; }
}

/* ---------------- save ---------------- */
function syncLegacyCategoryFields() {
  const cats = product.value.assigned_category_ids || [];
  const subs = product.value.assigned_subcategory_ids || [];
  product.value.category_id = cats.length ? cats[0] : '';
  product.value.sub_category_id = subs.length ? subs[0] : '';
}

/**
 * Edit sends variants as bracket fields; PHP drops fields beyond
 * max_input_vars without an error, and the update would then delete the
 * variants it no longer "sees". Refuse to save rather than lose them.
 */
async function fitsInputLimit(fd) {
  let fields = 1; // _method
  for (const [, value] of fd.entries()) if (!(value instanceof File)) fields += 1;
  if (fields <= 900) return true;
  let limit = 1000;
  try {
    const data = await http.get('product_tools/limits');
    limit = Number(data?.max_input_vars) || limit;
  } catch (e) { /* keep the PHP default */ }
  if (fields < limit) return true;
  message.error(t('Too_Many_Variants_Save', { n: variants.value.length, fields, limit }));
  return false;
}

async function submit() {
  try {
    await formRef.value.validate();
  } catch (e) {
    message.error(t('Please_fill_the_form_correctly'));
    return;
  }
  submitting.value = true;
  syncLegacyCategoryFields();
  variants.value.forEach(updateVariantLabel);
  product.value.is_variant = product.value.type === 'is_variant' && variants.value.length > 0;

  const fd = new FormData();
  const { assigned_category_ids: cats, assigned_subcategory_ids: subs, ...rest } = product.value;
  Object.entries(rest).forEach(([k, v]) => fd.append(k, v === null || v === undefined ? '' : v));
  fd.append('multi_category_ids', JSON.stringify(cats || []));
  fd.append('multi_subcategory_ids', JSON.stringify(subs || []));
  fd.append('axes', JSON.stringify(product.value.type === 'is_variant' ? axes.value : []));
  fd.append('specs', JSON.stringify(specs.value
    .filter(r => r.attribute_id && String(r.value ?? '').trim())
    .map(r => ({ attribute_id: r.attribute_id, value: String(r.value).trim() }))));

  if (materiels.value.length && product.value.type === 'is_combo') {
    fd.append('materiels', JSON.stringify(materiels.value));
  }

  // Variants: create sends one JSON blob, edit sends bracket fields (legacy).
  // Packs never travel inside the variants payload — they go in "packs" below.
  if (variants.value.length) {
    if (isEdit.value) {
      variants.value.forEach((v, i) => {
        Object.entries(v).forEach(([k, val]) => {
          if (k === 'imageFile' || k === 'imagePreview' || k === 'packs' || k === 'opening' || k === 'tier_prices') return;
          // Every bracket field counts against PHP's max_input_vars, and fields
          // past the limit are dropped silently — which would DELETE the
          // variants at the end of the list. Skip what the server never reads
          // (var_id) and values it treats as empty anyway.
          if (k === 'var_id') return;
          if (k === 'options') {
            Object.entries(val || {}).forEach(([attrId, value]) => fd.append(`variants[${i}][options][${attrId}]`, value ?? ''));
            return;
          }
          if ((k === 'gtin' || k === 'image') && (val === '' || val === null || val === undefined || val === 'no-image.png')) return;
          if ((k === 'wholesale' || k === 'min_price') && !(Number(val) > 0)) return;
          fd.append(`variants[${i}][${k}]`, val === null || val === undefined ? '' : val);
        });
        if (v.imageFile) fd.append(`variant_images[${i}]`, v.imageFile);
      });
    } else {
      fd.append('variants', JSON.stringify(variants.value.map(({ imageFile, imagePreview, packs: _p, opening: _o, tier_prices: _t, ...r }) => r)));
      variants.value.forEach((v, i) => {
        if (v.imageFile) fd.append(`variant_images[${i}]`, v.imageFile);
      });
    }
  }

  // Multi-Pack Selling: single products send the flat list; variant products
  // send every variant's rows tagged with the variant id (existing) and name
  // (so packs of variants created in this same submit can be resolved).
  if (enableMultiPack.value) {
    if (product.value.type === 'is_single') {
      ensureDefaultPack();
      fd.append('packs', JSON.stringify(packs.value));
    } else if (product.value.type === 'is_variant' && variants.value.length) {
      const rows = [];
      variants.value.forEach(v => {
        ensureVariantDefaultPack(v);
        v.packs.forEach(pk => rows.push({ ...pk, product_variant_id: v.id || null, variant_name: v.text }));
      });
      fd.append('packs', JSON.stringify(rows));
    }
  }

  // Price levels: the whole list (an emptied field removes that price).
  if (priceTiers.value.length && ['is_single', 'is_variant'].includes(product.value.type)) {
    fd.append('tier_prices', JSON.stringify(tierPriceRows()));
  }

  fd.append('tags', JSON.stringify(tags.value || []));
  fd.append('faqs', JSON.stringify(faqs.value || []));

  if (isEdit.value) {
    const wl = {};
    warehouses.value.forEach(w => {
      wl[w.id] = { warehouse_location_id: warehouseRows.value[w.id]?.warehouse_location_id || null };
    });
    fd.append('warehouse_locations', JSON.stringify(wl));
  } else if (product.value.type === 'is_single' && Object.keys(warehouseRows.value).length) {
    fd.append('warehouses', JSON.stringify(warehouseRows.value));
  } else if (product.value.type === 'is_variant' && variants.value.length) {
    // Opening stock per variant: { warehouse_id: [qty by variant position] } —
    // positions match the `variants` payload, which is the backend insert order.
    const vo = {};
    warehouses.value.forEach(w => {
      vo[w.id] = variants.value.map(v => Number(v.opening?.[w.id]) || 0);
    });
    fd.append('variant_opening', JSON.stringify(vo));
  }

  // Gallery — payload shape differs between create and edit (legacy).
  gallery.value.forEach(g => { if (g._file) fd.append('gallery_images[]', g._file); });
  if (isEdit.value) {
    const order = gallery.value.filter(g => g.id).map((g, i) => ({ id: g.id, sort_order: i }));
    const mainRow = gallery.value.find(g => g.is_main);
    const pending = gallery.value.filter(g => g._file);
    const hasChanges = galleryRemoveIds.value.length > 0 || order.length > 0 || pending.length > 0;
    if (hasChanges) {
      fd.append('product_gallery_json', JSON.stringify({
        remove: galleryRemoveIds.value,
        order,
        main_id: mainRow && mainRow.id ? mainRow.id : null,
        main_pending_index: mainRow && !mainRow.id ? pending.indexOf(mainRow) : null,
      }));
    }
  } else if (gallery.value.length) {
    let mainIndex = gallery.value.findIndex(g => g.is_main);
    if (mainIndex < 0) mainIndex = 0;
    fd.append('product_gallery_json', JSON.stringify({ main_index: mainIndex }));
  }

  if (isEdit.value && !(await fitsInputLimit(fd))) {
    submitting.value = false;
    return;
  }

  try {
    if (isEdit.value) {
      fd.append('_method', 'put');
      await http.postForm(`products/${id.value}`, fd);
      message.success(t('Successfully_Updated'));
    } else {
      await http.postForm('products', fd);
      message.success(t('Successfully_Created'));
    }
    router.push('/products');
  } catch (e) {
    const errors = e?.data?.errors;
    if (errors?.code?.length) {
      codeExists.value = errors.code[0];
      message.error(errors.code[0]);
    } else if (errors?.variants?.length) {
      message.error(errors.variants[0]);
    } else if (errors) {
      Object.values(errors).flat().forEach(m => message.error(String(m)));
    } else {
      message.error(e?.data?.message || t('InvalidData'));
    }
  } finally {
    submitting.value = false;
  }
}

/* ---------------- bootstrap ---------------- */
function indexLocations(list) {
  const by = {};
  (list || []).forEach(loc => {
    const wid = loc.warehouse_id;
    if (!by[wid]) by[wid] = [];
    by[wid].push({ id: loc.id, label: loc.name ? `${loc.code} - ${loc.name}` : loc.code });
  });
  locationsByWarehouse.value = by;
}

onMounted(async () => {
  loadPriceTiers();
  try {
    if (isEdit.value) {
      const data = await http.get(`products/${id.value}/edit`);
      const p = data.product || {};
      categories.value = data.categories || [];
      subcategories.value = data.all_subcategories || data.subcategories || [];
      brands.value = data.brands || [];
      sizeGuides.value = data.size_guides || [];
      units.value = data.units || [];
      subUnits.value = data.units_sub || [];
      warehouses.value = data.warehouses || [];
      indexLocations(data.warehouse_locations);
      showGtin.value = data.show_product_gtin !== false;
      showSerialTracking.value = data.show_serial_tracking === true;
      if (data.product_addons) addons.value = { ...addons.value, ...data.product_addons };
      enableMultiPack.value = data.enable_multi_pack_selling === true;

      product.value = { ...product.value, ...p };
      catalogAttributes.value = data.catalog_attributes || [];
      axes.value = (p.axes || []).map(Number);
      delete product.value.axes;
      specs.value = [];
      (p.specs || []).forEach(row => addSpec(Number(row.attribute_id), row.value));
      delete product.value.specs;
      // legacy: seed the multi-selects from the scalar columns when empty
      if (!Array.isArray(product.value.assigned_category_ids) || !product.value.assigned_category_ids.length) {
        product.value.assigned_category_ids = p.category_id ? [p.category_id] : [];
      }
      if (!Array.isArray(product.value.assigned_subcategory_ids) || !product.value.assigned_subcategory_ids.length) {
        product.value.assigned_subcategory_ids = p.sub_category_id ? [p.sub_category_id] : [];
      }
      // Opening a product keeps its own attributes: only a later category change fills a template in.
      templateCategory = product.value.assigned_category_ids[0] ?? null;
      onCategoriesChange();

      variants.value = (p.ProductVariant || []).map(v => ({ ...v, options: { ...(v.options || {}) } }));
      const packRows = (p.packs || []).map(x => ({
        id: x.id, name: x.name, barcode: x.barcode || '', multiplier: Number(x.multiplier), price: Number(x.price),
        is_active: !!x.is_active, is_default: !!x.is_default,
        product_variant_id: x.product_variant_id || null,
      }));
      const tierRows = Array.isArray(p.tier_prices) ? p.tier_prices : [];
      delete product.value.tier_prices;
      tierPrices.value = Object.fromEntries(tierRows.filter(r => !r.product_variant_id).map(r => [r.tier_id, Number(r.price)]));
      variants.value.forEach(v => {
        v.tier_prices = Object.fromEntries(tierRows.filter(r => r.product_variant_id === v.id).map(r => [r.tier_id, Number(r.price)]));
      });
      if (product.value.type === 'is_variant') {
        // Per-variant lists: hang each pack on its variant row.
        variants.value.forEach(v => {
          v.packs = packRows.filter(x => x.product_variant_id === v.id);
          if (enableMultiPack.value) ensureVariantDefaultPack(v);
        });
      } else {
        packs.value = packRows.filter(x => !x.product_variant_id);
        if (enableMultiPack.value && product.value.type === 'is_single') ensureDefaultPack();
      }
      tags.value = Array.isArray(p.tags) ? p.tags.slice() : [];
      faqs.value = Array.isArray(p.faqs)
        ? p.faqs.map(f => ({ question: f.question || '', answer: f.answer || '' })) : [];
      gallery.value = (p.product_images || []).map(r => ({
        _uid: `e-${r.id}`, id: r.id, url: r.image_url || `/images/products/${r.image_path || r.image}`,
        is_main: !!r.is_main, sort_order: r.sort_order,
      }));
      if (p.type === 'is_combo') {
        materiels.value = data.materiels || [];
        loadComboProducts();
      }

      const existing = {};
      (data.product_warehouse_locations || []).forEach(r => {
        existing[r.warehouse_id] = r.warehouse_location_id || null;
      });
      warehouseRows.value = Object.fromEntries(
        warehouses.value.map(w => [w.id, { qte: w.qte ?? 0, warehouse_location_id: existing[w.id] || null }]));

      if (product.value.unit_id && !subUnits.value.length) await loadSubUnits(product.value.unit_id);
    } else {
      const data = await http.get('products/create');
      catalogAttributes.value = data.catalog_attributes || [];
      categories.value = data.categories || [];
      subcategories.value = data.subcategories || [];
      brands.value = data.brands || [];
      sizeGuides.value = data.size_guides || [];
      units.value = data.units || [];
      warehouses.value = data.warehouses || [];
      indexLocations(data.warehouse_locations);
      showGtin.value = data.show_product_gtin !== false;
      showSerialTracking.value = data.show_serial_tracking === true;
      if (data.product_addons) addons.value = { ...addons.value, ...data.product_addons };
      defaultSpecs();
      enableMultiPack.value = data.enable_multi_pack_selling === true;
      if (units.value.length === 1) product.value.unit_id = units.value[0].id;
      if (enableMultiPack.value) ensureDefaultPack();
      warehouseRows.value = Object.fromEntries(
        warehouses.value.map(w => [w.id, { qte: w.qte ?? 0, warehouse_location_id: null }]));
    }
  } catch (e) {
    message.error(apiError(e));
    router.push('/products');
    return;
  } finally {
    loadingRecord.value = false;
  }
});
</script>

<style scoped>
.specs-item :deep(.ant-form-item-control-input-content) { display: flex; flex-direction: column; gap: 8px; align-items: stretch; }
.spec-row { display: flex; gap: 8px; align-items: center; }
.spec-attr { flex: 0 0 38%; min-width: 0; }
.spec-value { flex: 1; min-width: 0; }
.spec-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.opening-stock { margin-bottom: 16px; }
.opening-stock summary { cursor: pointer; font-weight: 600; padding-block: 12px; }

.quick-add {
  font-size: 12px;
  display: inline-block;
  margin-top: 4px;
}
.variant-grid {
  margin-bottom: 16px;
  padding: 12px;
  border: 1px dashed rgba(5, 5, 5, 0.15);
  border-radius: 8px;
}
.variant-grid-hint {
  margin: 0 0 12px;
  color: rgba(0, 0, 0, 0.55);
  font-size: 13px;
}
.variant-grid-presets {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  margin-top: 4px;
  font-size: 12px;
}
.variant-grid-list { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; max-height: 180px; overflow: auto; }
.variant-grid-chip { padding: 2px 10px; border-radius: 999px; font-size: 12px; border: 1px solid transparent; }
.variant-grid-chip.is-new { color: #389e0d; background: rgba(82, 196, 26, 0.08); border-color: rgba(82, 196, 26, 0.3); font-weight: 600; }
.variant-grid-chip.is-existing { color: rgba(0, 0, 0, 0.35); background: rgba(0, 0, 0, 0.03); text-decoration: line-through; }
.variant-grid-more { font-size: 12px; color: rgba(0, 0, 0, 0.45); align-self: center; }
.axes-row { display: flex; gap: 12px; align-items: flex-start; flex-wrap: wrap; margin-bottom: 4px; }
.axes-pick { flex: 1 1 320px; margin-bottom: 8px; }
.axes-actions { padding-top: 30px; }
.axis-cell { display: flex; align-items: center; gap: 6px; }
.axis-dot { width: 14px; height: 14px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, 0.15); flex: none; }
.variant-thumb {
  width: 40px;
  height: 40px;
  object-fit: cover;
  border-radius: 6px;
  cursor: pointer;
}
.variant-pack-block {
  margin-bottom: 16px;
}
.packs-help { margin: 0 0 12px; color: rgba(0, 0, 0, 0.55); font-size: 13px; }
.pack-own-code { color: rgba(0, 0, 0, 0.45); font-size: 12px; }
.variant-pack-block:last-child {
  margin-bottom: 0;
}
.variant-pack-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}
/* Opening stock — one tile per warehouse, auto-flowing responsive grid. */
.wh-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 12px;
}
.wh-tile {
  border: 1px solid rgba(128, 128, 128, 0.22);
  border-radius: 10px;
  padding: 12px;
  transition: border-color 0.15s, box-shadow 0.15s;
}
.wh-tile:hover {
  border-color: rgba(33, 77, 53, 0.5);
  box-shadow: 0 2px 10px rgba(0, 0, 0, 0.06);
}
.wh-head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}
.wh-icon {
  width: 30px;
  height: 30px;
  border-radius: 8px;
  background: rgba(33, 77, 53, 0.12);
  color: #214d35;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  flex: none;
}
.wh-name {
  font-weight: 600;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.wh-fields {
  display: flex;
  gap: 8px;
}
.wh-qty {
  width: 90px;
  flex: none;
}
/* Variant opening stock: one "name + qty" row per variant inside the tile. */
.wh-variants {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.wh-variant-row {
  display: flex;
  align-items: center;
  gap: 8px;
}
.wh-variant-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
}
.wh-loc {
  flex: 1;
  min-width: 0;
}
.faq-row {
  display: flex;
  gap: 8px;
  margin-bottom: 8px;
}
.gallery {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
  gap: 10px;
  margin-top: 12px;
}
.gallery-tile {
  border: 1px solid rgba(5, 5, 5, 0.1);
  border-radius: 8px;
  padding: 4px;
}
.gallery-tile.main {
  border-color: #1677ff;
  box-shadow: 0 0 0 1px #1677ff inset;
}
.gallery-tile img {
  width: 100%;
  height: 70px;
  object-fit: cover;
  border-radius: 5px;
  display: block;
}
.gallery-actions {
  display: flex;
  gap: 2px;
  margin-top: 4px;
}
.gallery-actions :deep(.ant-btn) {
  flex: 1;
  padding: 0;
  min-width: 0;
  font-size: 11px;
  height: 22px;
}
</style>
