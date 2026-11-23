<template>
    <LoadingComponent :props="loading" />
    <section class="mb-12">
        <div class="container">
            <div class="row">
                <!-- Height held for the breadcrumb, which arrives after the
                     product: it used to push the whole page down 24px when it
                     did - the biggest layout shift on the product page. -->
                <div class="col-12 min-h-[24px]">
                    <CategoryBreadcrumbComponent :categories="categories" />
                </div>

                <!-- Until this product has loaded: the page's real shape, so the
                     gallery and the details do not jump when the data lands,
                     instead of the previous product or a blank. -->
                <template v-if="!productReady">
                    <div class="col-12 sm:col-6 lg:col-5" aria-hidden="true">
                        <div class="pd-skel aspect-square rounded-2xl"></div>
                        <div class="grid grid-cols-4 gap-3 mt-3">
                            <div v-for="n in 4" :key="n" class="pd-skel aspect-square rounded-lg"></div>
                        </div>
                    </div>
                    <div class="col-12 sm:col-6 lg:col-7 lg:pl-10" aria-hidden="true">
                        <div class="pd-skel h-9 w-11/12 rounded-lg mb-3"></div>
                        <div class="pd-skel h-9 w-2/3 rounded-lg mb-6"></div>
                        <div class="pd-skel h-8 w-40 rounded-lg mb-6"></div>
                        <div class="pd-skel h-5 w-48 rounded mb-10"></div>
                        <div class="pd-skel h-12 w-56 rounded-full mb-6"></div>
                        <div class="pd-skel h-24 w-full rounded-2xl"></div>
                    </div>
                </template>

                <template v-else>
                <!-- Plain Swiper markup, drawn by Vue and turned into a carousel
                     by Swiper one frame later (initGallery). swiper/vue measured
                     itself the moment it mounted, which forced a full-page
                     layout (~170ms of a 4G phone's CPU) before the photo - the
                     page's largest paint - could appear. swiper.css already lays
                     this out as Swiper will: one full-width slide; app.css gives
                     the thumbnails Swiper's width and gap until it starts. The
                     same <img> elements stay on screen throughout. -->
                <div v-if="images.length" class="col-12 sm:col-6 lg:col-5">
                    <div ref="gallery" dir="ltr" class="swiper gallery-swiper aspect-square bg-gray-100">
                        <div class="swiper-wrapper">
                            <!-- Below 640px each photo comes as its 600px phone
                                 copy (phoneImage); the zoom still opens the
                                 preview. master.blade.php preloads the same
                                 URL for the first one at each width. -->
                            <div v-for="(image, index) in images" :key="index" class="swiper-slide w-full">
                                <inner-image-zoom :src="image" :zoomSrc="image" :zoomScale='1' zoomType="hover"
                                    :sources="gallerySources[index]"
                                    :alt="index === 0 ? product.name : `${product.name} image ${index + 1}`"
                                    :hideHint='true' />
                            </div>
                        </div>
                        <div ref="galleryPrev" class="swiper-button-prev"></div>
                        <div ref="galleryNext" class="swiper-button-next"></div>
                    </div>

                    <div ref="thumbs" dir="ltr" class="swiper thumb-swiper">
                        <div class="swiper-wrapper">
                            <div v-for="(image, index) in images" :key="index"
                                class="swiper-slide w-full cursor-pointer rounded-lg border border-gray-200 transition-all duration-500">
                                <!-- The slide's own URL at each width, so a
                                     thumbnail never costs a second download. -->
                                <picture class="block">
                                    <source v-if="phoneImage(index)" media="(max-width: 639px)" :srcset="phoneImage(index)">
                                    <img class="w-full rounded-lg border-2 border-gray-200 transition-all duration-500"
                                        :src="image" :alt="`${product.name} thumbnail ${index + 1}`"
                                        width="180" height="180" loading="lazy" decoding="async" />
                                </picture>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-else class="col-12 sm:col-6 lg:col-5">
                    <ProductImage :src="product.image" :alt="product.name || 'Product'" :width="1536" :height="1536"
                        img-class="w-full h-full object-cover rounded-2xl" eager />
                </div>

                <div class="col-12 sm:col-6 lg:col-7 lg:pl-10 pd-enter">
                    <!-- The page's one h1: the product. It was an h2, so the
                         rendered page had no main heading at all. -->
                    <!-- 24px on a phone: the names here run long, and at 30px
                         one took six lines before the price came into view. -->
                    <h1 class="text-2xl leading-snug sm:text-4xl sm:leading-tight font-bold capitalize mb-4 sm:mb-5">{{ product.name }}</h1>
                    <h3 class="flex items-start gap-4 mb-5">
                        <span class="text-2xl font-bold">
                            {{
                                currencyFormat(temp.price, setting.site_digit_after_decimal_point,
                                    setting.site_default_currency_symbol, setting.site_currency_position)
                            }}
                        </span>
                        <del v-if="product.is_offer" class="text-lg font-bold text-text">
                            {{
                                currencyFormat(temp.oldPrice, setting.site_digit_after_decimal_point,
                                    setting.site_default_currency_symbol, setting.site_currency_position)
                            }}
                        </del>
                    </h3>

                    <div class="flex flex-wrap items-center gap-2 border-b border-gray-100 mb-6 pb-6">
                        <starRating border-color="#C69E5F" :rounded-corners="true" :padding="2.5" :border-width="2.5"
                            :star-size="11" class="-mt-0.5" inactive-color="#FFFFFF" active-color="#C69E5F"
                            :round-start-rating="false" :show-rating="false" :read-only="true" :max-rating="5"
                            :rating="ratingValue" />
                        <div v-if="product.rating_star_count > 0" class="flex items-center gap-1">
                            <span class="text-base font-medium whitespace-nowrap text-text">
                                {{ (product.rating_star / product.rating_star_count).toFixed(1) }}
                            </span>
                            <!-- It already looked tappable (hover + pointer) but
                                 had no handler: reviews are the page's strongest
                                 trust signal and sat unnoticed in the third tab. -->
                            <button type="button" @click.prevent="openReviews"
                                class="text-base font-medium whitespace-nowrap text-text hover:text-primary cursor-pointer underline decoration-dotted">
                                ({{
                                    product.rating_star_count
                                }} {{ product.rating_star_count > 1 ? $t('label.reviews') : $t('label.review') }})
                            </button>
                        </div>
                    </div>

                    <VariationComponent v-if="initialVariations.length > 0 && variationComponent"
                        :method="selectedVariationMethod" :variations="initialVariations" />

                    <!-- Favourite and quantity on one row, as on the owner's
                         reference: a square filled heart (the logo's rose,
                         deeper with a filled heart once saved) beside a
                         bordered stepper with rose - and + icons. The
                         "Quantity" label stays for screen readers. -->
                    <dl class="flex flex-wrap items-center gap-x-6 gap-y-3 mb-8">
                        <dt class="sr-only">{{ $t('label.quantity') }}</dt>
                        <dd class="flex flex-wrap items-center gap-3">
                            <button type="button" @click="wishlist(product.wishlist = !product.wishlist)"
                                :aria-label="$t('button.favorite')" :title="$t('button.favorite')" :aria-pressed="!!product.wishlist"
                                :class="product.wishlist ? 'bg-primary-dark' : 'bg-primary hover:bg-primary-dark'"
                                class="shrink-0 w-12 h-12 rounded-xl flex items-center justify-center text-white text-xl transition-colors duration-300">
                                <i :class="[product.wishlist ? 'lab-fill-heart' : 'lab-line-heart', popped ? 'heart-pop' : '']"></i>
                            </button>
                            <!-- Thumb-sized: the - and + were 18px targets. The
                                 box pops once when the number really changes;
                                 the buttons press under the thumb. -->
                            <div class="flex items-center gap-1 w-32 h-12 px-1 rounded-xl border border-line bg-white"
                                :class="bumped ? 'qty-pop' : ''">
                                <button @click.prevent="quantityDecrement" type="button" :aria-label="$t('label.quantity') + ' -'"
                                    :class="temp.quantity === 1 ? 'cursor-not-allowed' : ''"
                                    class="lab-fill-circle-minus w-9 h-9 shrink-0 inline-flex items-center justify-center rounded-full text-xl leading-none text-primary transition-transform duration-press ease-out-soft hover:text-primary-dark active:scale-90"></button>
                                <input type="number" v-model.number="temp.quantity" v-on:keypress="onlyNumber($event)"
                                    v-on:keyup="quantityUp" v-on:blur="quantityUp" :aria-label="$t('label.quantity')"
                                    class="text-center w-full min-w-0 h-9 text-base font-medium bg-transparent">
                                <button @click.prevent="quantityIncrement" type="button" :aria-label="$t('label.quantity') + ' +'"
                                    :class="quantityAtLimit(temp) ? 'cursor-not-allowed' : ''"
                                    class="lab-fill-circle-plus w-9 h-9 shrink-0 inline-flex items-center justify-center rounded-full text-xl leading-none text-primary transition-transform duration-press ease-out-soft hover:text-primary-dark active:scale-90"></button>
                            </div>
                            <div v-if="!initialVariations.length || selectedVariation != null" class="ms-3">
                                <p v-if="stockShown.kind === 'count'" class="capitalize">
                                    {{ $t('label.available') }}:
                                    <b>({{ stockShown.count }}) </b>
                                    {{ product.unit }}
                                </p>
                                <!-- Sold beyond stock: it sells with nothing on the shelf. -->
                                <p v-else-if="stockShown.kind === 'order'" class="capitalize text-primary">
                                    {{ $t('label.available_to_order') }}
                                </p>
                                <p v-else class="capitalize text-danger">
                                    {{ $t('label.stock_out') }}
                                </p>
                            </div>
                        </dd>
                    </dl>

                    <dl v-if="temp.quantity > 1" class="flex flex-wrap items-center gap-x-6 gap-y-3 mb-8">
                        <dt class="capitalize text-lg font-semibold">{{ $t('label.total_price') }}:</dt>
                        <dd class="flex items-center gap-6 text-primary font-semibold text-lg">
                            {{
                                currencyFormat(temp.totalPrice, setting.site_digit_after_decimal_point,
                                    setting.site_default_currency_symbol, setting.site_currency_position)
                            }}
                        </dd>
                    </dl>

                    <!-- Add to Cart and Buy Now side by side, equal and filled,
                         as on the owner's reference and on Shajgoj and Daraz:
                         Add to Cart in the logo's blush with dark rose words,
                         Buy Now in its rose (straight to checkout with this
                         quantity and variation). The labels wrap rather than
                         spill on a 320 px phone. -->
                    <!-- A shade or size product greys both buttons until an
                         option is picked. It used to say nothing, so the product
                         read as unavailable: now the buttons stay tappable and
                         take the shopper to the picker, exactly as the phone
                         sticky bar below already does. Out of stock stays a
                         real refusal. -->
                    <div :ref="watchCartButtons" class="grid grid-cols-2 gap-3 max-w-md mb-3" :aria-busy="cartSubmitting">
                        <!-- The same confirmation the product card gives: the
                             button itself turns green and says "Added" for a
                             moment. The toast is top-right, nowhere near the
                             thumb on a phone, so the tap read as ignored. -->
                        <button @click.prevent="needsOption ? scrollToCartButtons() : addToCart()"
                            :disabled="cartSubmitting || (enableAddToCardButton && !needsOption)"
                            :aria-disabled="needsOption ? 'true' : null" type="button"
                            :aria-label="added ? $t('label.added') : $t('button.add_to_cart')"
                            :class="[needsOption ? 'opacity-50' : '', added ? 'bg-success text-white' : 'bg-primary-light text-primary-dark hover:bg-primary hover:text-white']"
                            class="cart-btn px-2 sm:px-4 text-sm sm:text-base">
                            <template v-if="added">
                                <svg class="cart-btn-tick w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                     stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M20 6 9 17l-5-5" />
                                </svg>
                                <span class="text-center">{{ $t('label.added') }}</span>
                            </template>
                            <template v-else>
                                <i class="lab-line-bag text-lg sm:text-xl"></i>
                                <span class="text-center">{{ $t("button.add_to_cart") }}</span>
                            </template>
                        </button>
                        <button @click.prevent="needsOption ? scrollToCartButtons() : buyNow()"
                            :disabled="cartSubmitting || (enableAddToCardButton && !needsOption)"
                            :aria-disabled="needsOption ? 'true' : null" :class="needsOption ? 'opacity-50' : ''" type="button"
                            class="buy-btn px-2 sm:px-4 bg-primary text-white text-sm sm:text-base shadow-btn-primary hover:bg-primary-dark">
                            <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z" />
                            </svg>
                            <span class="text-center">{{ $t('button.buy_now') }}</span>
                        </button>
                    </div>
                    <p v-if="needsOption" class="max-w-md mb-6 text-sm font-medium text-primary-dark">
                        {{ $t('message.choose_an_option_first') }}
                    </p>

                    <!-- What the shop promises, where the decision is made. All
                         of it used to live in the fourth tab, far below the
                         gallery on a phone. No charge and no day count here: the
                         exact figures belong to checkout and to the policy tab
                         (the third line opens it). -->
                    <ul class="max-w-md mb-8 p-4 rounded-2xl bg-primary-light text-sm leading-relaxed">
                        <li v-if="cashOnDeliveryOffered" class="flex items-start gap-2">
                            <svg class="w-4 h-4 mt-1 shrink-0 text-primary" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4L9 16.2z" />
                            </svg>
                            <span>{{ $t('message.fact_cash_on_delivery') }}</span>
                        </li>
                        <li class="flex items-start gap-2">
                            <svg class="w-4 h-4 mt-1 shrink-0 text-primary" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4L9 16.2z" />
                            </svg>
                            <span>{{ $t('message.fact_home_delivery') }}</span>
                        </li>
                        <li class="flex items-start gap-2">
                            <svg class="w-4 h-4 mt-1 shrink-0 text-primary" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4L9 16.2z" />
                            </svg>
                            <button type="button" @click.prevent="openShippingAndReturn"
                                class="font-semibold text-primary-dark underline decoration-dotted ltr:text-left rtl:text-right">
                                {{ $t('label.delivery_and_return_details') }}
                            </button>
                        </li>
                    </ul>

                    <!-- Order-by-chat, directly under the cart buttons. Sends
                         the product, its SKU, the chosen quantity and the page
                         link, so a customer who will not fill a checkout form
                         still reaches us with everything we need. -->
                    <OrderHelpComponent bare :product="orderHelpProduct" />

                    <!-- Phone only: on a phone the gallery fills the first screen,
                         so the price and Add to Cart sat out of sight. This bar
                         carries them while the real buttons are off screen, just
                         above the bottom menu. Teleported so no transformed
                         ancestor can pin it anywhere but the viewport. -->
                    <Teleport to="body">
                        <div v-if="productReady && !cartButtonsVisible"
                            class="lg:hidden fixed left-0 right-0 bottom-[60px] z-[9] flex items-center gap-3 px-4 pt-2 pb-3 bg-white shadow-[0_-6px_16px_rgba(0,0,0,0.08)]">
                            <div class="min-w-0 flex-1">
                                <p class="text-xs text-text truncate">{{ product.name }}</p>
                                <p class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="text-base font-bold">
                                        {{ currencyFormat(temp.price, setting.site_digit_after_decimal_point, setting.site_default_currency_symbol, setting.site_currency_position) }}
                                    </span>
                                    <del v-if="product.is_offer" class="text-xs font-semibold text-text">
                                        {{ currencyFormat(temp.oldPrice, setting.site_digit_after_decimal_point, setting.site_default_currency_symbol, setting.site_currency_position) }}
                                    </del>
                                </p>
                            </div>
                            <!-- The same equal pair as the row above, sized so
                                 the Bangla "add to cart" fits one line at 360 px.
                                 With no variation picked yet, both scroll up to
                                 the picker. -->
                            <div class="grid grid-cols-2 gap-2 shrink-0 w-[248px] max-w-[76%]">
                                <button type="button" @click.prevent="enableAddToCardButton ? scrollToCartButtons() : addToCart()"
                                    :disabled="cartSubmitting"
                                    class="cart-btn px-1.5 bg-primary-light text-primary-dark text-[13px] text-center">
                                    {{ $t('button.add_to_cart') }}
                                </button>
                                <button type="button" @click.prevent="enableAddToCardButton ? scrollToCartButtons() : buyNow()"
                                    :disabled="cartSubmitting"
                                    class="buy-btn px-1.5 bg-primary text-white text-[13px] text-center shadow-btn-primary">
                                    {{ $t('button.buy_now') }}
                                </button>
                            </div>
                        </div>
                    </Teleport>
                </div>
                </template>
            </div>
        </div>
    </section>

    <section :class="relatedProducts.length > 0 ? 'mb-12' : 'mb-24'">
        <div class="container">
            <div class="row">
                <div class="col-12">
                    <div class="rounded-[32px] border border-line">
                        <nav class="flex flex-wrap items-center p-4 sm:py-6 sm:px-8 gap-3 sm:gap-6">
                            <button type="button"
                                @click.prevent="multiTargets($event, 'tab-btn', 'tab-div', 'tab_details')"
                                class="tab-btn active text-sm sm:text-base font-bold leading-5 capitalize py-2 sm:py-3.5 px-5 sm:px-8 rounded-full border border-line">
                                {{ $t('label.details') }}
                            </button>

                            <button type="button"
                                @click.prevent="multiTargets($event, 'tab-btn', 'tab-div', 'tab_videos')"
                                class="tab-btn text-sm sm:text-base font-bold leading-5 capitalize py-2 sm:py-3.5 px-5 sm:px-8 rounded-full border border-line">
                                {{ $t('label.videos') }}
                            </button>

                            <!-- refs: the rating count and the facts strip open
                                 these tabs by clicking them, which reuses the
                                 existing multiTargets handler (it reads
                                 event.currentTarget). -->
                            <button type="button" ref="reviewsTab"
                                @click.prevent="multiTargets($event, 'tab-btn', 'tab-div', 'tab_reviews')"
                                class="tab-btn text-sm sm:text-base font-bold leading-5 capitalize py-2 sm:py-3.5 px-5 sm:px-8 rounded-full border border-line">
                                {{ $t('label.reviews') }}
                            </button>
                            <button type="button" ref="shippingTab"
                                @click.prevent="multiTargets($event, 'tab-btn', 'tab-div', 'tab_shipping_and_return')"
                                class="tab-btn text-sm sm:text-base font-bold leading-5 capitalize py-2 sm:py-3.5 px-5 sm:px-8 rounded-full border border-line">
                                {{ $t('label.shipping_and_return') }}
                            </button>
                        </nav>

                        <div id="tab_details" class="tab-div active p-4 sm:p-8 sm:pt-6 border-t border-line">
                            <h3 class="capitalize text-2xl sm:text-3xl font-bold mb-4">
                                {{ $t('label.product_details') }}
                            </h3>
                            <div class="text-description" v-html="withImageAlts(product.details)"></div>
                            <ProductSeoBlocks :name="product.name" :about="product.about" :faqs="product.faqs" :facts="product.facts" />
                        </div>

                        <div id="tab_videos" class="tab-div p-4 sm:p-8 sm:pt-6 border-t border-line">
                            <h3 class="capitalize text-2xl sm:text-3xl font-bold mb-4">
                                {{ $t('label.product_videos') }}
                            </h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-8 items-start">
                                <!-- embed_url is the provider's player; a pasted watch
                                     link (Facebook, YouTube) refuses to be framed. The
                                     player fills whatever frame it gets, so the frame
                                     takes the video's own shape: a reel is 9:16 and
                                     phone-width, anything else 16:9 across the column. -->
                                <div v-for="video in videos" :key="video.id"
                                    :class="video.portrait ? 'w-full max-w-[340px] mx-auto aspect-[9/16]' : 'w-full aspect-video'"
                                    class="rounded-2xl overflow-hidden bg-black">
                                    <iframe :src="video.embed_url || video.link"
                                        :title="product.name + ' - ' + video.provider_name" loading="lazy"
                                        allow="autoplay; clipboard-write; encrypted-media; picture-in-picture; web-share"
                                        allowfullscreen scrolling="no"
                                        class="w-full h-full border-0"></iframe>
                                </div>
                            </div>
                        </div>

                        <div id="tab_reviews" class="tab-div p-4 sm:p-8 sm:pt-6 border-t border-line">
                            <div v-if="product.can_review || product.my_review" class="rounded-2xl shadow-card bg-white p-4 sm:p-6 mb-6">
                                <h4 v-if="product.can_review" class="text-xl font-bold capitalize mb-4">{{ $t('label.you_bought_this_rate_it') }}</h4>
                                <RateProductComponent :key="product.id" compact
                                    :product="{ id: product.id, name: product.name, image: product.image, slug: product.slug }"
                                    :review="product.my_review" :save="saveReview" :can-manage-photos="true" @saved="reloadProduct" />
                            </div>
                            <h3 class="capitalize text-2xl sm:text-3xl font-bold mb-4">
                                {{ $t('label.product_reviews') }}
                            </h3>
                            <div class="flex flex-wrap items-center gap-2 border-b border-gray-100 mb-6 pb-6">
                                <starRating border-color="#C69E5F" :rounded-corners="true" :padding="2.5"
                                    :border-width="2.5" :star-size="11" class="-mt-0.5" inactive-color="#FFFFFF"
                                    active-color="#C69E5F" :round-start-rating="false" :show-rating="false"
                                    :read-only="true" :max-rating="5"
                                    :rating="(product.rating_star / product.rating_star_count)" />
                                <div v-if="product.rating_star_count > 0" class="flex items-center gap-1">
                                    <span class="text-base font-medium whitespace-nowrap text-text">
                                        {{ (product.rating_star / product.rating_star_count).toFixed(1) }}
                                    </span>
                                    <span
                                        class="text-base font-medium whitespace-nowrap text-text hover:text-primary cursor-pointer">
                                        ({{
                                            product.rating_star_count
                                        }} {{
                                            product.rating_star_count > 1 ? $t('label.reviews') : $t('label.review')
                                        }})
                                    </span>
                                </div>
                            </div>

                            <div v-for="review in reviews?.slice()?.reverse()" class="mb-8">
                                <h4 class="text-lg font-semibold capitalize mb-2 flex justify-between">{{ review.name }} 
                                    <span class="text-sm font-normal">{{ review.date }}</span>
                                </h4>
                                <div class="flex flex-wrap items-center gap-2 mb-3">
                                    <starRating border-color="#C69E5F" inactive-color="#FFFFFF" active-color="#C69E5F"
                                        :rounded-corners="true" :padding="2.5" :border-width="2.5" :star-size="11"
                                        class="-mt-0.5" :round-start-rating="false" :show-rating="false"
                                        :read-only="true" :max-rating="5" :rating="review.star" />
                                </div>
                                <p class="mb-4">{{ review.review }}</p>


                                <div class="flex flex-wrap gap-4" v-if="review.images.length > 0">
                                    <img v-for="reviewImage in review.images" :src="reviewImage" alt="image"
                                        class="w-20 rounded-lg" @click="previewImage(reviewImage)">
                                </div>
                            </div>

                            <button v-if="product.rating_star_count > reviews.length" @click.prevent="readMore"
                                type="button" class="flex items-center justify-center gap-3 w-fit mx-auto text-primary">
                                <span class="text-lg font-medium capitalize">{{ $t('label.read_more') }}</span>
                                <i class="lab-line-chevron-down text-sm"></i>
                            </button>
                        </div>

                        <div id="tab_shipping_and_return" class="tab-div p-4 sm:p-8 sm:pt-6 border-t border-line">
                            <h3 class="capitalize text-2xl sm:text-3xl font-bold mb-4">
                                {{ $t('label.product_shipping_and_return') }}</h3>
                            <div class="text-description" v-html="withImageAlts(product.shipping_and_return)"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section v-if="relatedProducts.length > 0" class="mb-24 sm:mb-20">
        <div class="container">
            <div class="flex items-center justify-between gap-4 mb-5 sm:mb-7">
                <h2 class="text-2xl sm:text-4xl font-bold capitalize">
                    {{ $t('label.related_products') }}
                </h2>
            </div>
            <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 sm:gap-6">
                <ProductListComponent v-if="relatedProducts.length > 0" :products="relatedProducts" />
            </div>
        </div>
    </section>

    <div id="imagePreviewModal" class="modal flex items-center"  @click="hidePreviewImage">
            <div class="max-w-lg w-full mx-auto relative ">
                        <button 
                            @click="hidePreviewImage" 
                            class="absolute top-2 right-2 text-white bg-black bg-opacity-50 rounded-full w-8 h-8 hover:bg-opacity-75"
                        >  ✕</button>
                <img data-modal="imagePreviewModal" :src="previewImg" alt="return" class="w-full h-full rounded-lg object-cover" />
            </div>
    </div>

</template>

<script>
import { ref } from "vue";
// Swiper's core, not swiper/vue: see initGallery().
import Swiper from 'swiper';
import afterPaint from "../../../services/afterPaint";
import { FreeMode, Navigation, Thumbs } from 'swiper/modules';
import LoadingComponent from "../components/LoadingComponent";
import starRating from "vue-star-rating";
import targetService from "../../../services/targetService";
import pixelService from "../../../services/pixelService";
import router from "../../../router";
import CategoryBreadcrumbComponent from "../components/CategoryBreadcrumbComponent";
import ProductListComponent from "../components/ProductListComponent";
import VariationComponent from "../components/VariationComponent";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";
import { useHead } from '@vueuse/head';
import 'vue-inner-image-zoom/lib/vue-inner-image-zoom.css';

import InnerImageZoom from 'vue-inner-image-zoom';
import ProductImage from "../components/ProductImage";
import ProductSeoBlocks from "./ProductSeoBlocks";
import OrderHelpComponent from "../components/OrderHelpComponent.vue";
import RateProductComponent from "../components/RateProductComponent.vue";
import { normalizeQuantity, quantityAtLimit } from "../components/quantityControl";
import { stockLine } from "../../../services/storefrontStockLine";
import ActivityEnum from "../../../enums/modules/activityEnum";

export default {
    name: "ProductDetailsComponent",
    components: {
        VariationComponent,
        ProductListComponent,
        CategoryBreadcrumbComponent,
        starRating,
        LoadingComponent,
        OrderHelpComponent,
        ProductImage,
        ProductSeoBlocks,
        RateProductComponent,
        'inner-image-zoom': InnerImageZoom
    },
    setup() {
        const seoHead = ref({});
        useHead(seoHead);
        return {
            seoHead,
        }
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            props: {
                search: {
                    slug: null,
                    review_limit: 3
                }
            },
            enableAddToCardButton: true,
            cartSubmitting: false,
            // The short "Added" state on the page's own Add to Cart button.
            added: false,
            addedTimer: null,
            // One pop of the quantity stepper when the number changes.
            bumped: null,
            bumpTimer: null,
            // One pop of the heart when the product is saved - the same
            // feedback the listing card gives for the same action.
            popped: false,
            popTimer: null,
            // Stamps each load of this page: only the newest one's answers may
            // paint anything (see show()).
            loadTicket: 0,
            // Whether the page's own Add to Cart row is on screen; the phone's
            // sticky bar shows while it is not. Starts true so the bar never
            // flashes up before the row has been measured.
            cartButtonsVisible: true,
            cartButtonsObserver: null,
            selectedVariation: null,
            variationComponent: false,
            initProduct: {
                isVariation: false,
                variationId: null,
                sku: null,
                stock: 0,
                shelfStock: null,
                quantity: 1,
                discount: 0,
                price: 0,
                oldPrice: 0,
                totalPrice: 0,
                maximum_purchase_quantity: 0
            },
            temp: {
                name: "",
                image: "",
                isVariation: false,
                variationId: null,
                productId: 0,
                sku: null,
                stock: 0,
                shelfStock: null,
                taxes: {},
                shipping: {},
                quantity: 1,
                discount: 0,
                price: 0,
                oldPrice: 0,
                totalPrice: 0,
                maximum_purchase_quantity: 0
            },
            previewImg:null,
        }
    },
    computed: {
        // The line under the quantity box: the shelf, not the cart's cap.
        stockShown: function () {
            return stockLine(this.temp.stock, this.temp.shelfStock);
        },
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        // Only what the shop has switched on, never a promise of our own.
        cashOnDeliveryOffered: function () {
            const setting = this.setting || {};

            return typeof setting.site_cash_on_delivery !== "undefined"
                && Number(setting.site_cash_on_delivery) === ActivityEnum.ENABLE;
        },
        // The buy buttons are greyed for two different reasons: a shade is
        // still to be picked (this one - recoverable, so say so and take her
        // to the picker) or the product has no stock (a real refusal).
        needsOption: function () {
            return this.initialVariations.length > 0 && !this.selectedVariation;
        },
        categories: function () {
            return this.$store.getters["frontendProductCategory/ancestorsAndSelf"];
        },
        // Only the shades of the product on screen. The store holds whichever
        // variation request answered last, which on a slow connection can be
        // the product the shopper has already left - and those shades would
        // both block this product's Add to Cart and, if one were picked, go
        // into the cart with this product's id.
        initialVariations: function () {
            const list = this.$store.getters["frontendProductVariation/initialVariation"] || [];
            const owner = this.$store.getters["frontendProductVariation/initialVariationProductId"];
            const shown = (this.product || {}).id;

            if (owner && shown && Number(owner) !== Number(shown)) {
                return [];
            }

            return list;
        },
        product: function () {
            return this.$store.getters["frontendProduct/show"];
        },
        // 0 until a review exists: dividing by a zero count gave the star
        // widget NaN, which it rendered as "Rated NaN stars out of 5".
        ratingValue: function () {
            const count = Number(this.product?.rating_star_count) || 0;
            return count > 0 ? Number(this.product.rating_star) / count : 0;
        },
        // The store still holds the previously viewed product until this
        // page's own request answers.
        productReady: function () {
            const product = this.product || {};

            return !!product.slug && product.slug === this.$route.params.slug;
        },
        images: function () {
            return this.$store.getters["frontendProduct/showImages"];
        },
        // `images` as phones should get them (Product::phonePreviews): the
        // same URL where no phone copy has been generated.
        phoneImages: function () {
            return (this.product && this.product.phone_images) || [];
        },
        // inner-image-zoom's <source> list per slide; undefined = plain <img>.
        gallerySources: function () {
            return this.images.map((image, index) => {
                const phone = this.phoneImage(index);
                return phone ? [{ srcSet: phone, media: "(max-width: 639px)" }] : undefined;
            });
        },
        videos: function () {
            return this.$store.getters["frontendProduct/showVideos"];
        },
        reviews: function () {
            return  this.$store.getters["frontendProduct/showReviews"];
            //return reviews?.reverse();
        },
        relatedProducts: function () {
            return this.$store.getters["frontendProduct/relatedProducts"];
        },
        // Read from `temp`, not from the product, so the WhatsApp message
        // follows the variation and quantity the customer actually picked —
        // both of which change the price they are asking about.
        orderHelpProduct: function () {
            return {
                name: this.product.name,
                sku: this.temp.sku,
                quantity: this.temp.quantity,
                price: this.temp.price
            };
        },
    },
    mounted() {
        this.show();
        this.showRelatedProduct();
        // Coming back to a product the store still holds: ready already.
        this.scheduleGallery();
    },
    beforeUnmount() {
        this.destroyGallery();
        clearTimeout(this.addedTimer);
        clearTimeout(this.bumpTimer);
        clearTimeout(this.popTimer);
        if (this.cartButtonsObserver) {
            this.cartButtonsObserver.disconnect();
        }
    },
    methods: {
        /**
         * Turns the gallery markup into the photo carousel and its thumbnail
         * strip - after the first photo has been painted, not before.
         *
         * Swiper reads its own size as it starts, and on a page the app has
         * just drawn that read forces a full-page layout: ~170ms of a 4G
         * phone's CPU that swiper/vue spent inside the render, before the
         * photo (the page's largest paint) could appear. Here the photo is
         * painted first (services/afterPaint.js). The <img> elements are the
         * ones already on screen - Swiper only adds its classes and styles.
         */
        /** The phone copy of photo `index`, or null when it is the same file. */
        phoneImage: function (index) {
            const phone = this.phoneImages[index];
            return phone && phone !== this.images[index] ? phone : null;
        },
        scheduleGallery: function () {
            this.destroyGallery();
            if (!this.productReady || !this.images.length) {
                return;
            }
            this.cancelGallery = afterPaint(() => this.initGallery());
        },
        initGallery: function () {
            const { gallery, thumbs, galleryPrev, galleryNext } = this.$refs;
            if (!gallery || !thumbs) {
                return;
            }
            const thumbSwiper = new Swiper(thumbs, {
                modules: [FreeMode],
                spaceBetween: 12,
                slidesPerView: 4,
                freeMode: true,
                watchSlidesProgress: true,
            });
            const photoSwiper = new Swiper(gallery, {
                modules: [Navigation, Thumbs],
                spaceBetween: 10,
                navigation: { prevEl: galleryPrev, nextEl: galleryNext, addIcons: false },
                thumbs: { swiper: thumbSwiper },
            });
            this.gallerySwipers = [photoSwiper, thumbSwiper];
        },
        destroyGallery: function () {
            if (this.cancelGallery) {
                this.cancelGallery();
                this.cancelGallery = null;
            }
            for (const swiper of this.gallerySwipers || []) {
                if (swiper && !swiper.destroyed) {
                    swiper.destroy(true, true);
                }
            }
            this.gallerySwipers = [];
        },
        quantityAtLimit,
        /**
         * Admin-written descriptions often paste in images (some from other
         * sites) with no alt text. Each gets the product's name, so screen
         * readers and Google Images know what it shows. An image that already
         * has alt text keeps it.
         */
        withImageAlts: function (html) {
            if (!html || typeof html !== 'string') {
                return html;
            }
            const escape = { '&': '&amp;', '"': '&quot;', '<': '&lt;', '>': '&gt;' };
            const alt = String(this.product?.name || '').replace(/[&"<>]/g, (c) => escape[c]);

            return html.replace(/<img\b(?![^>]*\balt\s*=)/gi, `<img alt="${alt}"`);
        },
        // Function ref: the row only exists once the product has loaded, and
        // is re-rendered when another product is opened.
        watchCartButtons: function (el) {
            if (!el || typeof IntersectionObserver === "undefined") {
                return;
            }
            if (!this.cartButtonsObserver) {
                this.cartButtonsObserver = new IntersectionObserver((entries) => {
                    this.cartButtonsVisible = entries[entries.length - 1].isIntersecting;
                });
            }
            if (this.cartButtonsElement !== el) {
                if (this.cartButtonsElement) {
                    this.cartButtonsObserver.unobserve(this.cartButtonsElement);
                }
                this.cartButtonsElement = el;
                this.cartButtonsObserver.observe(el);
            }
        },
        // A product with variations cannot be added until one is picked, so
        // the bar takes the customer up to the choices instead.
        scrollToCartButtons: function () {
            if (this.cartButtonsElement) {
                this.cartButtonsElement.scrollIntoView({ behavior: "smooth", block: "center" });
            }
        },
        onlyNumber: function (e) {
            return appService.onlyNumber(e);
        },
        currencyFormat: function (amount, decimal, currency, position) {
            return appService.currencyFormat(amount, decimal, currency, position);
        },
        multiTargets: function (event, commonBtnClass, commonDivClass, targetID) {
            targetService.multiTargets(event, commonBtnClass, commonDivClass, targetID)
        },
        // Clicking the tab's own button reuses the handler above, so the tab
        // opens exactly as it does when the shopper taps it herself.
        openTab: function (ref) {
            const button = this.$refs[ref];

            if (!button || typeof button.click !== "function") {
                return;
            }

            button.click();

            if (typeof button.scrollIntoView === "function") {
                button.scrollIntoView({ behavior: "smooth", block: "start" });
            }
        },
        openReviews: function () {
            this.openTab("reviewsTab");
        },
        openShippingAndReturn: function () {
            this.openTab("shippingTab");
        },
        wishlist: function (toggle) {
            // Saving pops the heart, as it does on the listing card; removing
            // one does not (nothing is being added).
            if (toggle) {
                this.popped = true;
                clearTimeout(this.popTimer);
                this.popTimer = setTimeout(() => {
                    this.popped = false;
                }, 450);
            }

            this.$store.dispatch("frontendWishlist/toggle", {
                product_id: this.product.id,
                toggle: toggle
            }).then((res) => {
                if (toggle) {
                    pixelService.addToWishlist(this.product);
                }
            }).catch((err) => {
                // No response at all on a dropped connection.
                if (err && err.response && err.response.status === 401) {
                    this.product.wishlist = false;
                    router.push({ name: "auth.login" });
                } else {
                    this.product.wishlist = !toggle;
                }
            });
        },
        readMore: function () {
            this.props.search.review_limit += 1;
            this.show();
        },
        previewImage: function (img) {
            this.previewImg = img;
            appService.modalShow('#imagePreviewModal');
        },
        hidePreviewImage: function () {
             appService.modalHide('#imagePreviewModal');
        },
        saveReview: function (form, review) {
            return this.$store.dispatch('frontendProductReview/saveFor', { form, reviewId: review ? review.id : null });
        },
        // Re-dispatches the same load the page already uses, with the same
        // search payload, so the reviews list and the can_review/my_review
        // flags refresh after a rating is saved.
        reloadProduct: function () {
            this.$store.dispatch("frontendProduct/show", this.props.search).catch(() => {});
        },
        show: function () {
            if (typeof this.$route.params.slug !== "undefined") {
                this.enableAddToCardButton = true;
                this.selectedVariation = null;
                this.variationComponent = false;
                this.loading.isActive = true;
                this.props.search.slug = this.$route.params.slug;
                // Product-to-product navigation starts another load while this
                // one is still in flight, and the slowest answer used to win:
                // every callback below belongs to this ticket only.
                const ticket = ++this.loadTicket;
                const slug = this.$route.params.slug;
                const stale = () => this.loadTicket !== ticket || this.$route.params.slug !== slug;
                this.$store.dispatch("frontendProduct/show", this.props.search).then((res) => {
                    if (stale()) {
                        return;
                    }
                    // The event an ad click is retargeted from: it tells Meta
                    // which product this visitor looked at, which is what
                    // catalogue ads and "viewed but did not buy" audiences are
                    // built on.
                    pixelService.viewContent(res.data.data);

                    this.initProduct = {
                        isVariation: false,
                        variationId: null,
                        sku: res.data.data.sku,
                        stock: res.data.data.stock,
                        shelfStock: res.data.data.shelf_stock ?? null,
                        quantity: 1,
                        discount: 0,
                        price: res.data.data.price,
                        oldPrice: res.data.data.old_price,
                        totalPrice: res.data.data.price,
                        maximum_purchase_quantity: res.data.data.maximum_purchase_quantity
                    };
                    this.temp = {
                        name: res.data.data.name,
                        image: res.data.data.image,
                        isVariation: false,
                        variationId: null,
                        productId: res.data.data.id,
                        sku: res.data.data.sku,
                        stock: res.data.data.stock,
                        shelfStock: res.data.data.shelf_stock ?? null,
                        taxes: res.data.data.taxes,
                        shipping: res.data.data.shipping,
                        quantity: 1,
                        discount: 0,
                        price: res.data.data.price,
                        oldPrice: res.data.data.old_price,
                        totalPrice: res.data.data.price,
                        maximum_purchase_quantity: res.data.data.maximum_purchase_quantity
                    };

                    this.$store.dispatch("frontendProductCategory/ancestorsAndSelf", res.data.data.category_slug).then((categoryRes) => {
                        if (stale()) {
                            return;
                        }
                        this.loading.isActive = false;
                    }).catch((err) => {
                        if (stale()) {
                            return;
                        }
                        this.loading.isActive = false;
                    });

                    this.$store.dispatch("frontendProductVariation/initialVariation", res.data.data.id).then((initVariationRes) => {
                        // The shades of a product the shopper has left must not
                        // open this product's picker (nor block its button).
                        if (stale()) {
                            return;
                        }
                        if (initVariationRes.data.data.length > 0) {
                            this.variationComponent = true;
                        }

                        if (!initVariationRes.data.data.length && res.data.data.stock > 0) {
                            this.enableAddToCardButton = false;
                        }
                        this.loading.isActive = false;
                    }).catch((err) => {
                        if (stale()) {
                            return;
                        }
                        this.loading.isActive = false;
                    });

                    this.updateSeoHead(res.data.data);
                }).catch((err) => {
                    if (stale()) {
                        return;
                    }
                    this.loading.isActive = false;
                    // A removed product (an old Facebook link, say): show the
                    // shop's "not found" screen at the same address - the
                    // server already answered 404 - instead of an empty
                    // product template.
                    if (err && err.response && err.response.status === 404) {
                        this.$router.replace({
                            name: 'route.notFound',
                            params: { pathMatch: this.$route.path.substring(1).split('/') },
                            query: this.$route.query,
                            hash: this.$route.hash,
                        });
                    }
                });
            }
        },
        updateSeoHead: function (product) {
            const seo = product.seo || {};
            // Same rule as the server-rendered <title> (master.blade.php):
            // "<name> Price in Bangladesh" when there is no SEO title, and the
            // shop name added only when the title does not already carry it -
            // the imported titles end in "| Suglow BD", which used to become
            // "... | Suglow BD | SUGLOW" as soon as the app took over the tab.
            const title = seo.title || `${product.name} Price in Bangladesh`;
            const company = this.setting.company_name || 'Suglow';
            const fullTitle = title.toLowerCase().includes(String(company).toLowerCase())
                ? title
                : `${title} | ${company}`;
            const descriptionSource = seo.description || product.details || product.name;
            const firstBlock = descriptionSource
                .replace(/<\/p>\s*<p>\s*(?:<br\s*\/?>|&nbsp;|\s)*\s*<\/p>\s*<p>/gi, "</p>\n\n<p>")
                .split(/\r?\n\s*\r?\n/)[0]
            const description = firstBlock
                .replace(/<[^>]*>/g, ' ')
                .replace(/&amp;/g, '&')
                .replace(/&quot;/g, '"')
                .replace(/&#039;|&apos;/g, "'")
                .replace(/\s+/g, ' ')
                .trim()
                .slice(0, 160);
            const canonical = `${window.location.origin}/product/${encodeURIComponent(product.slug)}`;
            const image = seo.cover || product.image;
            const keywords = Array.isArray(seo.meta_keyword) ? seo.meta_keyword.join(', ') : '';

            this.seoHead = {
                title: fullTitle,
                link: [
                    { key: 'canonical', rel: 'canonical', href: canonical },
                ],
                meta: [
                    { key: 'description', name: 'description', content: description },
                    { key: 'keywords', name: 'keywords', content: keywords },
                    { key: 'robots', name: 'robots', content: 'index, follow, max-image-preview:large' },
                    { key: 'og:type', property: 'og:type', content: 'product' },
                    { key: 'og:title', property: 'og:title', content: title },
                    { key: 'og:description', property: 'og:description', content: description },
                    { key: 'og:image', property: 'og:image', content: image },
                    { key: 'og:url', property: 'og:url', content: canonical },
                    { key: 'og:site_name', property: 'og:site_name', content: company },
                    { key: 'twitter:card', name: 'twitter:card', content: 'summary_large_image' },
                    { key: 'twitter:title', name: 'twitter:title', content: title },
                    { key: 'twitter:description', name: 'twitter:description', content: description },
                    { key: 'twitter:image', name: 'twitter:image', content: image },
                ].filter((tag) => tag.content),
            };
        },
        showRelatedProduct: function () {
            if (typeof this.$route.params.slug !== "undefined") {
                this.loading.isActive = true;
                this.props.search.slug = this.$route.params.slug;
                this.$store.dispatch("frontendProduct/relatedProducts", {
                    slug: this.$route.params.slug,
                    rand: 8
                }).then((res) => {
                    this.loading.isActive = false;
                }).catch((err) => {
                    this.loading.isActive = false;
                });
            }
        },
        selectedVariationMethod: function (variation) {
            this.enableAddToCardButton = true;
            this.selectedVariation = null;

            this.temp.isVariation = this.initProduct.isVariation;
            this.temp.variationId = this.initProduct.variationId;
            this.temp.sku = this.initProduct.sku;
            this.temp.stock = this.initProduct.stock;
            this.temp.shelfStock = this.initProduct.shelfStock;
            this.temp.quantity = this.initProduct.quantity;
            this.temp.discount = this.initProduct.discount;
            this.temp.price = this.initProduct.price;
            this.temp.oldPrice = this.initProduct.oldPrice;
            this.temp.totalPrice = this.initProduct.price;
            this.temp.maximum_purchase_quantity = this.initProduct.maximum_purchase_quantity;

            if (variation) {

                this.selectedVariation = variation;

                this.temp.isVariation = true;
                this.temp.variationId = variation.id;
                this.temp.sku = variation.sku;
                this.temp.stock = variation.stock;
                this.temp.shelfStock = variation.shelf_stock ?? null;
                this.temp.quantity = 1;
                this.temp.discount = 0;
                this.temp.price = variation.price;
                this.temp.oldPrice = variation.old_price;
                this.temp.totalPrice = variation.price;
                this.temp.maximum_purchase_quantity = variation.maximum_purchase_quantity;

                if (variation.stock > 0) {
                    this.enableAddToCardButton = false;
                }
            }
        },
        quantityUp: function (event) {
            // While the box is being typed in, an empty box is allowed; on
            // leaving it, anything that is not a whole number above 0 is 1.
            const typing = event && event.type === "keyup";
            if (typing && this.temp.quantity === "") {
                return;
            }
            if (Number(this.temp.maximum_purchase_quantity) > 0 && Number(this.temp.quantity) > Number(this.temp.maximum_purchase_quantity)) {
                alertService.error(this.$t('message.purchase_limit_exceeded'));
            }
            this.temp.quantity = normalizeQuantity(this.temp.quantity, this.temp);

            this.totalPriceSetup();
        },
        quantityIncrement: function () {
            this.stepQuantity(normalizeQuantity(normalizeQuantity(this.temp.quantity) + 1, this.temp));
        },
        quantityDecrement: function () {
            this.stepQuantity(normalizeQuantity(normalizeQuantity(this.temp.quantity) - 1, this.temp));
        },
        /**
         * Sets the stepper's value and pops the box once if it really moved -
         * at the shelf's limit the number stays put, so nothing should pop.
         */
        stepQuantity: function (quantity) {
            const moved = quantity !== Number(this.temp.quantity);
            this.temp.quantity = quantity;
            this.totalPriceSetup();
            if (moved) {
                this.popQuantity(true);
            }
        },
        popQuantity: function (key) {
            clearTimeout(this.bumpTimer);
            this.bumped = key;
            this.bumpTimer = setTimeout(() => {
                this.bumped = null;
            }, 220);
        },
        totalPriceSetup: function () {
            this.temp.totalPrice = (this.temp.price * this.temp.quantity);
        },
        buyNow: function () {
            return this.addToCart({ checkout: true });
        },
        addToCart: async function (options = {}) {
            if (this.cartSubmitting || this.enableAddToCardButton || !this.productReady ||
                Number(this.temp.stock) <= 0 || (this.initialVariations.length && !this.selectedVariation)) {
                return false;
            }

            this.cartSubmitting = true;
            const slug = this.$route.params.slug;
            const quantity = normalizeQuantity(this.temp.quantity, this.temp);
            // Snapshot the selected price, variation and quantity before the lookup.
            const line = {
                name: this.temp.name,
                // Lets the cart row link back here and lets the cart re-read
                // this line's price later (frontendCart/sync).
                slug: slug,
                product_id: this.temp.productId,
                image: this.temp.image,
                variation_names: '',
                variation_id: this.temp.variationId,
                sku: this.temp.sku,
                product_sku: this.initProduct.sku || '',
                stock: this.temp.stock,
                taxes: this.temp.taxes,
                shipping: this.temp.shipping,
                quantity,
                discount: this.temp.discount,
                price: this.temp.price,
                old_price: this.temp.oldPrice,
                total_price: this.temp.price * quantity,
                maximum_purchase_quantity: this.temp.maximum_purchase_quantity,
                price_source: 'catalogue',
                campaign_id: null,
            };

            try {
                if (this.selectedVariation) {
                    const response = await this.$store.dispatch('frontendProductVariation/ancestorsToString', this.selectedVariation.id);
                    line.variation_names = response.data.data;
                }
                // A slow lookup must not add the old product after navigation.
                if (this.$route.params.slug !== slug || !this.productReady) {
                    this.cartSubmitting = false;
                    return false;
                }
                await this.$store.dispatch('frontendCart/lists', line);
            } catch (error) {
                const message = ['stockOut', 'maximum_quantity'].includes(error?.message)
                    ? this.$t('message.maximum_quantity')
                    : error?.response?.data?.message || this.$t('message.something_went_wrong');
                alertService.error(message);
                this.cartSubmitting = false;
                return false;
            }

            // The guard stays on until checkout navigation has finished.
            try {
                try {
                    pixelService.addToCart({
                        id: line.product_id, sku: line.product_sku,
                        variation_id: line.variation_id, price: line.price,
                    }, quantity);
                } catch (_) {}

                if (options.checkout === true && this.$route.params.slug === slug) {
                    await this.$router.push({ name: 'frontend.checkout.checkout' });
                } else {
                    alertService.success(this.$t('message.add_to_cart'));
                    this.added = true;
                    clearTimeout(this.addedTimer);
                    this.addedTimer = setTimeout(() => {
                        this.added = false;
                    }, 1600);
                }
                return true;
            } finally {
                this.cartSubmitting = false;
            }
        }
    },
    watch: {
        $route() {
            this.show();
            this.showRelatedProduct();
        },
        // The gallery's markup is drawn with the product (and redrawn for
        // another product's photos); the carousel is built after that paint.
        productReady: { flush: "post", handler() { this.scheduleGallery(); } },
        images: { flush: "post", handler() { this.scheduleGallery(); } },
    }
}
</script>

<style scoped>
/* Placeholder blocks while the product loads. */
.pd-skel {
    background: linear-gradient(100deg, rgb(var(--cream-deep)) 30%, rgb(var(--cream)) 50%, rgb(var(--cream-deep)) 70%);
    background-size: 220% 100%;
    animation: pd-shimmer 1.3s ease-in-out infinite;
}

@keyframes pd-shimmer {
    from { background-position: 120% 0; }
    to { background-position: -120% 0; }
}

/* The details settle in when they replace the placeholder. */
.pd-enter {
    animation: pd-enter 0.45s cubic-bezier(0.22, 1, 0.36, 1);
}

@keyframes pd-enter {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: none; }
}

@media (prefers-reduced-motion: reduce) {
    .pd-skel,
    .pd-enter {
        animation: none;
    }
}
</style>
